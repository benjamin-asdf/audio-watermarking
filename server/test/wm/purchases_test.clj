(ns wm.purchases-test
  (:require [clojure.string :as str]
            [clojure.test :refer [deftest is testing use-fixtures]]
            [wm.api :as api]
            [wm.api-test :as t]
            [wm.db :as db]
            [wm.payload :as payload]))

(use-fixtures :each t/reset-db)

(def creator {:id "creator" :version 1})

(defn final-work!
  "Registers a work and returns its id."
  [session]
  (let [id (get-in (t/call :post "/api/works" t/record session) [:json :work-id])]
    (is (= 204 (:status (t/call :post (str "/api/works/" id "/finalize")
                                {:fingerprint t/fingerprint :audio-sha256 (apply str (repeat 64 "a"))} session))))
    id))

(defn buy!
  [work-id buyer-id licence session]
  (t/call :post (str "/api/works/" work-id "/purchases") {:buyer-id buyer-id :licence licence} session))

(defn purchase-payload
  [id]
  (:payload-hex (db/q1 t/ds ["SELECT payload_hex FROM purchases WHERE id = ?" (parse-long id)])))

(deftest create-is-idempotent
  (let [session (t/login! "shop@example.org")
        work-id (final-work! session)
        {:keys [status json]} (buy! work-id "order-1" creator session)]
    (is (= 201 status))
    (is (= #{:id :work-id :buyer-id :licence :revoked :created-at} (set (keys json))))
    (is (= [work-id "order-1" false "creator" 1]
           [(:work-id json) (:buyer-id json) (:revoked json) (get-in json [:licence :id]) (get-in json [:licence :version])]))
    (testing "same licence: same purchase"
      (let [again (buy! work-id "order-1" creator session)]
        (is (= [200 json] [(:status again) (:json again)]))))
    (testing "another licence: conflict"
      (is (= 409 (:status (buy! work-id "order-1" {:id "exclusive" :version 1} session)))))
    (testing "another buyer: another ID"
      (is (not= (:id json) (get-in (buy! work-id "order-2" creator session) [:json :id]))))
    (testing "the same request many times at once gives one purchase"
      (let [answers (mapv deref (mapv (fn [_] (future (buy! work-id "rush" creator session))) (range 12)))]
        (is (= 1 (count (set (map #(get-in % [:json :id]) answers)))))
        (is (= {201 1 200 11} (frequencies (map :status answers))))))))

(deftest create-checks
  (let [session (t/login! "shop@example.org")
        work-id (final-work! session)
        pending (get-in (t/call :post "/api/works" t/record session) [:json :work-id])]
    (is (= 409 (:status (buy! pending "o" creator session))) "work not registered yet")
    (is (= 404 (:status (buy! work-id "o" creator (t/login! "other@example.org")))))
    (is (= 401 (:status (buy! work-id "o" creator nil))))
    (is (= 400 (:status (buy! work-id "o" {:id "nope" :version 1} session))))
    (is (= 400 (:status (buy! work-id "o" {:id "creator" :version 2} session))))
    (is (= 400 (:status (buy! work-id "" creator session))))
    (is (= 400 (:status (buy! work-id "a\u0000b" creator session))))
    (is (= 201 (:status (buy! work-id (apply str (repeat 64 "x")) creator session))))
    (is (= 400 (:status (buy! work-id (apply str (repeat 65 "x")) creator session))))))

(deftest list-and-revoke
  (let [session (t/login! "shop@example.org")
        other (t/login! "other@example.org")
        [a b] [(final-work! session) (final-work! session)]
        pa (:json (buy! a "buyer" creator session))
        pb (:json (buy! b "buyer" creator session))
        listed (fn [query s]
                 (let [r ((api/handler t/system) {:request-method :get :uri "/api/me/purchases" :query-string query
                                                  :headers {"authorization" (str "Bearer " s)}})]
                   (set (re-seq #"(?<=\"id\":\")\d+" (slurp (:body r))))))]
    (is (= #{(:id pa) (:id pb)} (listed nil session)))
    (is (= #{(:id pa)} (listed (str "work-id=" a) session)))
    (is (= #{} (listed "work-id=99999999999999999999" session)))
    (is (= #{} (listed (str "work-id=" a) other)))
    (is (= 404 (:status (t/call :post (str "/api/purchases/" (:id pa) "/revoke") nil other))))
    (dotimes [_ 2]
      (let [r (t/call :post (str "/api/purchases/" (:id pa) "/revoke") nil session)]
        (is (= [200 (assoc pa :revoked true)] [(:status r) (:json r)]))))
    (is (false? (:revoked (:json (buy! b "buyer" creator session)))) "others stay valid")))

(deftest lookup-resolves-purchases
  (let [session (t/login! "shop@example.org")
        work-id (final-work! session)
        {:keys [id]} (:json (buy! work-id "secret-buyer" creator session))
        lookup (fn [fingerprint] (t/call :post "/api/lookup" (cond-> {:candidates ["ffff" (purchase-payload id)]}
                                                              fingerprint (assoc :fingerprint fingerprint))))]
    (let [{:keys [json]} (lookup (subvec t/fingerprint 50 120))]
      (is (= ["verified" work-id] [(:status json) (get-in json [:work :work-id])]))
      (is (= #{:id :licence :revoked} (set (keys (:purchase json)))))
      (is (= [id "creator" false] [(get-in json [:purchase :id]) (get-in json [:purchase :licence :id])
                                   (get-in json [:purchase :revoked])]))
      (is (not (str/includes? (pr-str json) "secret-buyer"))))
    (is (= "id-found" (get-in (lookup nil) [:json :status])))
    (is (= "audio-differs" (get-in (lookup (vec (repeat 70 0x55555555))) [:json :status])))
    (t/call :post (str "/api/purchases/" id "/revoke") nil session)
    (is (true? (get-in (lookup nil) [:json :purchase :revoked])))
    (testing "a work ID has no purchase"
      (let [payload (:payload-hex (db/q1 t/ds ["SELECT payload_hex FROM works WHERE id = ?" (parse-long work-id)]))]
        (is (not (contains? (:json (t/call :post "/api/lookup" {:candidates [payload]})) :purchase)))))
    (testing "a purchase ID is not a work"
      (is (= 404 (:status (t/call :get (str "/api/works/" id))))))))

(deftest ids-are-unique-across-works-and-purchases
  (let [session (t/login! "shop@example.org")
        work-id (parse-long (final-work! session))
        drawing (fn [ids] (let [left (atom ids)] (fn [_] (let [id (first @left)] (swap! left rest) id))))]
    (testing "a purchase that draws a work's ID draws again, and the other way round"
      (with-redefs [payload/random-work-id (drawing [work-id 1001])]
        (is (= "1001" (get-in (buy! work-id "b" creator session) [:json :id]))))
      (with-redefs [payload/random-work-id (drawing [1001 work-id 1002])]
        (is (= "1002" (get-in (t/call :post "/api/works" t/record session) [:json :work-id])))))
    (testing "both tables race for the same IDs: each goes to exactly one"
      (let [ids (range 5000 5100)
            {:keys [account-id]} (db/q1 t/ds ["SELECT account_id FROM works WHERE id = ?" work-id])
            work #(db/q1 t/ds ["INSERT INTO works (id, account_id, engine, payload_hex) VALUES (?, ?, 'x', ?)
                                ON CONFLICT DO NOTHING RETURNING id" % account-id (str "w" %)])
            purchase #(db/q1 t/ds ["INSERT INTO purchases (id, work_id, buyer_id, licence_id, licence_version, engine, payload_hex)
                                    VALUES (?, ?, ?, 'creator', 1, 'x', ?) ON CONFLICT DO NOTHING RETURNING id"
                                   % work-id (str "r" %) (str "p" %)])]
        (doseq [id ids]
          (let [start (promise)
                a (future @start (work id))
                b (future @start (purchase id))]
            (deliver start true)
            (is (= 1 (count (keep deref [a b]))))))
        (is (= 0 (:n (db/q1 t/ds ["SELECT count(*) AS n FROM works JOIN purchases USING (id)"]))))))))

(deftest migration-claims-existing-works
  (let [work-id (parse-long (final-work! (t/login! "old@example.org")))]
    (db/q1 t/ds ["DELETE FROM earmark_ids"])
    (db/migrate! t/ds)
    (is (= [work-id] (map :id (db/q t/ds ["SELECT id FROM earmark_ids"]))))))
