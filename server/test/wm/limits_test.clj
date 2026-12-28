(ns wm.limits-test
  "Limits per account, deleting licences, plans and request sizes, through the ring handler. The races
  run against the real database."
  (:require [clojure.java.io :as io]
            [clojure.string :as str]
            [clojure.test :refer [deftest is testing use-fixtures]]
            [jsonista.core :as json]
            [wm.admin :as admin]
            [wm.api :as api]
            [wm.api-test :as t :refer [call ds login!]]
            [wm.bodies :as bodies]
            [wm.db :as db]
            [wm.jobs :as jobs]
            [wm.keys :as keys]
            [wm.licences :as licences]
            [wm.plans :as plans]
            [wm.store-test :as st]
            [wm.uploads :as uploads])
  (:import (java.nio.file Files)
           (java.nio.file.attribute FileAttribute)
           (java.util.concurrent CountDownLatch Semaphore)))

(use-fixtures :each t/reset-db)

(defn- status [& args] (:status (apply call args)))

(defn- at-once
  "Calls all fs at the same time, returns their values."
  [fs]
  (let [go (CountDownLatch. 1)
        results (mapv #(future (.await go) (%)) fs)]
    (.countDown go)
    (mapv deref results)))

(defn- new-licence! [session] (get-in (call :post "/api/me/licences" st/text-licence session) [:json :id]))

(defn- with-licence [id] (assoc t/record :licence {:id id :version 1}))

(defn- new-work! [session] (:json (call :post "/api/works" t/record session)))

(def ^:private audio {:fingerprint t/fingerprint :audio-sha256 (apply str (repeat 64 "a"))})

(defn- finalize! [session {:keys [work-id]}] (call :post (str "/api/works/" work-id "/finalize") audio session))

;; ---- limits per account

(deftest licence-limits
  (let [a (login! "a@example.org")
        b (login! "b@example.org")
        create #(call :post "/api/me/licences" st/text-licence %)]
    (with-redefs [licences/max-licences-per-account 3]
      (is (= {201 3 409 7} (frequencies (map :status (at-once (repeat 10 #(create a))))))
          "holds when all come at once")
      (is (str/includes? (get-in (create a) [:json :error]) "at most 3"))
      (is (= 201 (:status (create b))) "other accounts are not affected")
      (let [id (get-in (call :get "/api/me/licences" nil a) [:json :licences 0 :id])]
        (is (= 201 (status :post (str "/api/me/licences/" id "/versions") st/text-licence a)) "a version is no new licence")
        (is (= 204 (status :delete (str "/api/me/licences/" id) nil a)))
        (is (= 201 (:status (create a))) "deleting makes room")))
    (testing "documents of all versions count"
      (let [id (new-licence! b)
            size (count (.getBytes ^String (get-in st/text-licence [:document :text]) "UTF-8"))
            add #(call :post (str "/api/me/licences/" id "/versions") st/text-licence b)]
        (with-redefs [licences/max-documents-per-account (* 4 size)]
          (is (= {201 2 409 4} (frequencies (map :status (at-once (repeat 6 add))))))
          (is (= 409 (:status (create b)))))))))

(deftest key-limit
  (let [session (login! "a@example.org")
        create #(call :post "/api/me/keys" {:name "x" :scopes ["read"]} session)]
    (with-redefs [keys/max-keys-per-account 3]
      (let [answers (at-once (repeat 8 create))]
        (is (= {201 3 409 5} (frequencies (map :status answers))))
        (is (= 204 (status :delete (str "/api/me/keys/" (some #(get-in % [:json :id]) answers)) nil session)))
        (is (= 201 (:status (create))) "revoked keys do not count")))))

;; ---- deleting licences

(deftest delete-licence
  (let [a (login! "a@example.org")
        id (new-licence! a)
        uri (str "/api/me/licences/" id)]
    (is (= 401 (status :delete uri)))
    (is (= 404 (status :delete uri nil (login! "b@example.org"))))
    (is (= [404 404] (map #(status :delete (str "/api/me/licences/" %) nil a) ["creator" (random-uuid)])))
    (is (= 204 (status :delete uri nil a)))
    (is (= [404 404 404] [(status :delete uri nil a)
                          (status :get (str "/api/licences/" id))
                          (status :get (str "/api/licences/" id "/versions/1/document"))]))
    (is (= 422 (status :post "/api/works" (with-licence id) a)))
    (testing "an earlier version of a record counts, also of a work that was never finished"
      (let [id (new-licence! a)
            {:keys [work-id]} (:json (call :post "/api/works" (with-licence id) a))]
        (is (= 200 (status :put (str "/api/works/" work-id) t/record a)))
        (let [r (call :delete (str "/api/me/licences/" id) nil a)]
          (is (= 409 (:status r)))
          (is (string? (get-in r [:json :error]))))
        (is (= 200 (status :get (str "/api/licences/" id))))))
    (testing "a purchase counts, however the id was written and even when revoked"
      (let [id (new-licence! a)
            {:keys [work-id]} (st/final-work! a t/record)
            buy #(call :post (str "/api/works/" work-id "/purchases")
                       {:buyer-id "b" :licence {:id % :version 1}} a)
            bought (buy (str/upper-case id))]
        (is (= [201 200] [(:status bought) (:status (buy id))]))
        (is (= 200 (status :post (str "/api/purchases/" (get-in bought [:json :id]) "/revoke") nil a)))
        (is (= 409 (status :delete (str "/api/me/licences/" id) nil a)))))))

(deftest several-offered-licences
  (let [a (login! "a@example.org")
        own (new-licence! a)
        foreign (new-licence! (login! "b@example.org"))
        offered (fn [& ids] (assoc t/record :licences (mapv #(hash-map :id % :version 1) ids)))
        {:keys [work-id]} (st/final-work! a (offered "creator" own "creator"))
        work (:json (call :get (str "/api/works/" work-id)))]
    (is (= ["creator" own] (map :id (:licences work))) "complete, in order, without repeats")
    (is (every? #(and (:fields %) (:document-url %)) (:licences work)))
    (is (nil? (:licence work)))
    (is (every? :document-sha256 (get-in work [:record :licences])))
    (is (= 200 (status :put (str "/api/works/" work-id) (:record work) a)) "a record can be sent back as read")
    (is (= [] (:licences (:json (call :get (str "/api/works/" (:work-id (st/final-work! a t/record))))))))
    (is (= [422 422 400] (map #(status :post "/api/works" % a)
                              [(offered "creator" foreign)
                               (assoc (offered "creator") :licence {:id "creator" :version 1})
                               (assoc t/record :licences [])])))
    (is (= 409 (status :delete (str "/api/me/licences/" own) nil a)) "an offered licence is in use")))

(defn- dangling
  "References to custom licences that do not exist."
  []
  (:n (db/q1 ds ["SELECT count(*) AS n FROM
                    (SELECT record -> 'licence' ->> 'id' AS id FROM work_versions
                     UNION ALL SELECT licence_id FROM purchases) used
                  WHERE id LIKE '%-%-%-%-%' AND id NOT IN (SELECT id::text FROM licences)"])))

(deftest delete-races
  (let [a (login! "a@example.org")
        {:keys [work-id]} (st/final-work! a t/record)
        uses {:create #(call :post "/api/works" (with-licence %) a)
              :edit #(call :put (str "/api/works/" work-id) (with-licence %) a)
              :sell #(call :post (str "/api/works/" work-id "/purchases")
                           {:buyer-id (str (random-uuid)) :licence {:id % :version 1}} a)}]
    (doseq [[what use!] uses]
      (testing what
        (let [outcomes (doall (for [_ (range 40)]
                                (let [id (new-licence! a)
                                      [deleted used] (at-once [#(status :delete (str "/api/me/licences/" id) nil a)
                                                               #(:status (use! id))])]
                                  [deleted (< used 300)])))]
          (is (every? #{[204 false] [409 true]} outcomes) (pr-str (frequencies outcomes))))))
    (is (zero? (dangling)))))

(deftest delete-waits-for-a-reference-being-stored
  (let [a (login! "a@example.org")
        id (new-licence! a)
        hold! licences/hold!
        held (promise)]
    (with-redefs [licences/hold! (fn [tx id] (hold! tx id) (deliver held true) (Thread/sleep 500))]
      (let [create (future (status :post "/api/works" (with-licence id) a))]
        (is (deref held 5000 false))
        (is (= 409 (status :delete (str "/api/me/licences/" id) nil a)))
        (is (= 201 @create))))))

(deftest concurrent-edits-get-consecutive-versions
  (let [a (login! "a@example.org")
        {:keys [work-id]} (st/final-work! a t/record)]
    (is (= (range 2 10)
           (sort (map #(get-in % [:json :version])
                      (at-once (repeat 8 #(call :put (str "/api/works/" work-id) t/record a)))))))))

;; ---- plans

(def ^:private small-plans
  {"free" {:label "Free" :works 2 :purchase-ids false} "pro" {:label "Pro" :works 4 :purchase-ids true}})

(defmacro ^:private with-plans [& body]
  `(with-redefs [plans/plans small-plans
                 t/system (assoc t/system :enforce-plans true)]
     ~@body))

(defn- plan [session] (:json (call :get "/api/me/plan" nil session)))

(deftest plans-off-by-default
  (with-redefs [plans/plans small-plans]
    (let [a (login! "a@example.org")
          ids (doall (repeatedly 3 #(:work-id (st/final-work! a t/record))))]
      (is (= {:plan "free" :enforced false :works {:used 3 :limit 2} :purchase-ids false} (plan a)))
      (is (= 201 (status :post (str "/api/works/" (first ids) "/purchases")
                         {:buyer-id "b" :licence {:id "creator" :version 1}} a)))
      (is (= 401 (status :get "/api/me/plan"))))))

(deftest work-limit
  (with-plans
    (let [a (login! "a@example.org")
          pending (doall (repeatedly 10 #(new-work! a)))]
      (is (= {:plan "free" :enforced true :works {:used 0 :limit 2} :purchase-ids false} (plan a)) "pending works are free")
      (is (= {204 2 402 8} (frequencies (map :status (at-once (map (fn [w] #(finalize! a w)) pending)))))
          "holds when all come at once")
      (is (= {:used 2 :limit 2} (:works (plan a))))
      (testing "refused before anybody marks anything"
        (let [r (call :post "/api/works" t/record a)]
          (is (= [402 "works"] [(:status r) (get-in r [:json :limit])]))
          (is (string? (get-in r [:json :error])))))
      (let [final? #(= 200 (status :get (str "/api/works/" (:work-id %))))
            {finished true refused false} (group-by final? pending)]
        (is (= 204 (:status (finalize! a (first finished)))) "repeating the call for a registered work")
        (testing "a bigger plan, then back: everything stays usable, only new works are refused"
          (is (= "a@example.org: free -> pro, 2 of 4 marked tracks" (:out (admin/plan! ds " A@example.org" "pro"))))
          (is (= [204 204 402] (map #(:status (finalize! a %)) (take 3 refused))))
          (let [uri (str "/api/works/" (:work-id (first finished)))
                buy #(call :post (str uri "/purchases") {:buyer-id % :licence {:id "creator" :version 1}} a)
                bought (buy "b")]
            (is (= 201 (:status bought)))
            (admin/plan! ds "a@example.org" "free")
            (is (= {:plan "free" :enforced true :works {:used 4 :limit 2} :purchase-ids false} (plan a)))
            (is (= 402 (:status (finalize! a (last refused)))))
            (is (= 200 (status :put uri t/record a)))
            (is (every? final? (take 2 refused)))
            (is (= 200 (:status (buy "b"))) "an existing purchase")
            (let [r (buy "c")]
              (is (= [402 "purchase-ids"] [(:status r) (get-in r [:json :limit])])))
            (is (= 200 (status :post (str "/api/purchases/" (get-in bought [:json :id]) "/revoke") nil a)))))))))

(defn- upload!
  [uri session ^String data content-type]
  (let [r ((api/handler t/system) {:request-method :post :uri uri
                                   :headers {"content-type" content-type "authorization" (str "Bearer " session)}
                                   :body (io/input-stream (.getBytes data))})]
    (assoc r :json (when (re-find #"json" (get-in r [:headers "Content-Type"]))
                     (json/read-value (slurp (:body r)) json/keyword-keys-object-mapper)))))

(defn- fake-embed [_ out _]
  (spit out "marked")
  {:verified true :fingerprint t/fingerprint :duration 1.0 :sha256 (apply str (repeat 64 "b"))})

(defmacro ^:private with-marking [& body]
  `(let [dir# (.toFile (Files/createTempDirectory "wm-limits-test" (make-array FileAttribute 0)))]
     (try
       (with-redefs [t/system (merge t/system (jobs/make-queue dir#) {:embed-lock (Semaphore. 1) :embed fake-embed})]
         ~@body)
       (finally (uploads/delete-tree dir#)))))

(deftest work-limit-when-the-server-marks
  (with-plans
    (with-marking
      (let [a (login! "a@example.org")
            [w1 w2 w3 w4] (doall (repeatedly 4 #(new-work! a)))
            uri (fn [w k] (str "/api/works/" (:work-id w) "/" k))
            up #(upload! % a "audio" "audio/wav")
            queued (doall (for [w [w1 w2 w3]] (get-in (up (uri w "jobs")) [:json :id])))]
        (is (every? string? queued) "the limit counts registered works, not waiting jobs")
        (is (= 200 (:status (up (uri w4 "embed")))))
        (is (= [:done :failed :failed] (repeatedly 3 #(jobs/run-next! t/system))))
        (let [job (:json (call :get (str "/api/jobs/" (second queued)) nil a))]
          (is (= "failed" (:status job)))
          (is (str/includes? (:error job) "The Free plan includes 2 marked tracks")))
        (is (= {:used 2 :limit 2} (:works (plan a))))
        (testing "at the limit the upload is not even read"
          (doseq [k ["jobs" "embed"]]
            (let [r ((api/handler t/system)
                     {:request-method :post :uri (uri w2 k) :headers {"authorization" (str "Bearer " a)}
                      :body (proxy [java.io.InputStream] [] (read [& _] (throw (Error. "body was read"))))})]
              (is (= 402 (:status r)) k))))
        (testing "reached while /embed marks: nothing is registered or handed out"
          (admin/plan! ds "a@example.org" "pro")
          (with-redefs [t/system (assoc t/system :embed (fn [& args]
                                                          (admin/plan! ds "a@example.org" "free")
                                                          (apply fake-embed args)))]
            (let [r (up (uri w2 "embed"))]
              (is (= [402 "works"] [(:status r) (get-in r [:json :limit])]))))
          (is (= 404 (status :get (str "/api/works/" (:work-id w2)))))
          (is (.tryAcquire ^Semaphore (:embed-lock t/system)) "the lock is free again"))))))

(deftest embed-does-not-hand-out-a-second-file-for-one-id
  (with-marking
    (let [a (login! "a@example.org")
          w (new-work! a)]
      (with-redefs [t/system (assoc t/system :embed (fn [& args] (finalize! a w) (apply fake-embed args)))]
        (is (= 409 (:status (upload! (str "/api/works/" (:work-id w) "/embed") a "audio" "audio/wav"))))))))

(deftest admin-command
  (login! "a@example.org")
  (is (= {:out "a@example.org: free, 0 of 10 marked tracks"} (admin/plan! ds "a@example.org" nil)))
  (is (= {:error "no account for x@example.org"} (admin/plan! ds "x@example.org" "pro")))
  (is (= {:error "no such plan: gold (free, pro)"} (admin/plan! ds "a@example.org" "gold"))))

;; ---- request bodies

(deftest body-sizes
  (let [a (login! "a@example.org")
        post (fn [session headers ^String s]
               ((api/handler t/system)
                {:request-method :post :uri "/api/me/licences"
                 :headers (cond-> (assoc headers "content-type" "application/json")
                            session (assoc "authorization" (str "Bearer " session)))
                 :body (io/input-stream (.getBytes s))}))
        licence #(json/write-value-as-string (assoc-in st/text-licence [:document :text] (apply str (repeat % "x"))))
        large (licence (* 3 1024 1024))]
    (is (= 201 (:status (post a {} large))))
    (testing "without a login only small ones are parsed, with or without a length"
      (is (= 413 (:status (post nil {"content-length" (str (count large))} large))))
      (is (= 400 (:status (post nil {} large)))))
    (is (= 413 (:status (post a {"content-length" (str (inc bodies/large-bytes))} "{}"))))
    (is (= 400 (:status (post a {} (licence bodies/large-bytes)))))))

(deftest slow-uploads-end
  (let [file (java.io.File/createTempFile "wm-slow" ".audio")
        body (io/input-stream (byte-array 200000))]
    (try
      (is (nil? (uploads/receive! (io/input-stream (byte-array 200000)) file)))
      (with-redefs [uploads/too-slow? (fn [size _] (< 100000 size))]
        (is (= :too-slow (uploads/receive! body file))))
      (is (true? (#'uploads/too-slow? 1000 (- (System/nanoTime) 61000000000))))
      (is (false? (#'uploads/too-slow? 1000 (- (System/nanoTime) 30000000000))) "the first minute is free")
      (is (false? (#'uploads/too-slow? 100000000 (- (System/nanoTime) 61000000000))))
      (finally (.delete file)))))

(deftest unreadable-files-are-explained
  (with-redefs [t/system (assoc t/system :detect (fn [_] (throw (ex-info "x" {:error "Opus audio cannot be read yet"}))))]
    (let [r (upload! "/api/detect" nil "audio" "audio/wav")]
      (is (= 422 (:status r)))
      (is (str/includes? (get-in r [:json :error]) "Opus")))))

(deftest audio-sent-as-a-form
  (testing "curl --data-binary without a content type"
    (with-marking
      (let [a (login! "a@example.org")
            r (upload! (str "/api/works/" (:work-id (new-work! a)) "/jobs") a "a=b" "application/x-www-form-urlencoded")]
        (is (= 202 (:status r)))
        (is (= :done (jobs/run-next! t/system)))))))
