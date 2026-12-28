(ns wm.store-test
  "API keys, licences, resolve and video reports (API-store.md), through the ring handler."
  (:require [clojure.string :as str]
            [clojure.test :refer [deftest is testing use-fixtures]]
            [wm.api :as api]
            [wm.api-test :as t :refer [call ds login! system]]
            [wm.db :as db]
            [wm.licences :as licences]
            [wm.payload :as payload]
            [wm.videos :as videos]
            [wm.works :as works])
  (:import (java.util Base64)))

(use-fixtures :each t/reset-db)

(defn- base64 [^bytes b] (.encodeToString (Base64/getEncoder) b))

(def fields {:youtube true :monetization true :advertising false :credit true
             :credit-text "Music: {artist}" :exclusive false :term-months 12})

(def text-licence {:name "My licence" :fields fields :document {:type "text" :text "Be nice – always."}})

(defn- pdf-licence [^String content]
  (assoc text-licence :document {:type "pdf" :base64 (base64 (.getBytes content "UTF-8"))}))

(defn- new-key! [session & scopes]
  (:json (call :post "/api/me/keys" {:name "shop" :scopes scopes} session)))

(defn- status [& args] (:status (apply call args)))

(defn final-work!
  "Registers and finalizes a work. Returns the /api/works response."
  [session record]
  (let [{:keys [work-id] :as created} (:json (call :post "/api/works" record session))]
    (is (= 204 (status :post (str "/api/works/" work-id "/finalize")
                       {:fingerprint t/fingerprint :audio-sha256 (apply str (repeat 64 "a"))} session)))
    created))

;; ---- API keys

(deftest key-is-stored-as-hash-only
  (let [session (login! "a@example.org")
        {:keys [key id] :as created} (new-key! session "read" "store")]
    (is (re-matches #"emk_[A-Za-z0-9_-]{43}" key))
    (is (= {:name "shop" :scopes ["read" "store"] :last-used-at nil}
           (select-keys created [:name :scopes :last-used-at])))
    (let [stored (db/q1 ds ["SELECT key_hash = sha256(convert_to(?, 'UTF8')) AS hash_matches,
                                    k::text LIKE ? AS has_key FROM api_keys k" key (str "%" (subs key 4) "%")])]
      (is (= {:hash-matches true :has-key false} stored)))
    (testing "the list never shows the key again"
      (is (= [{:keys [:created-at :id :last-used-at :name :scopes] :id id}]
             (for [k (get-in (call :get "/api/me/keys" nil session) [:json :keys])]
               {:keys (sort (keys k)) :id (:id k)}))))))

(deftest key-scopes
  (let [session (login! "a@example.org")
        read-key (:key (new-key! session "read"))
        store-key (:key (new-key! session "store"))
        {:keys [work-id]} (final-work! session t/record)]
    (testing "read: GET only"
      (is (= [work-id] (map :id (:json (call :get "/api/me/works" nil read-key)))))
      (is (= 200 (status :get "/api/me/licences" nil read-key)))
      (is (= 403 (status :post "/api/works" t/record read-key)))
      (is (= 403 (status :put (str "/api/works/" work-id) t/record read-key)))
      (is (= 403 (status :post (str "/api/works/" work-id "/embed") nil read-key)))
      (is (= 403 (status :post "/api/me/licences" text-licence read-key)))
      (is (= 200 (status :post "/api/videos/report" {:url "https://youtu.be/dQw4w9WgXcQ" :candidates []} read-key))))
    (testing "store: everything a session may do"
      (is (= 200 (status :get "/api/me/works" nil store-key)))
      (is (= 200 (status :put (str "/api/works/" work-id) t/record store-key)))
      (is (= 201 (status :post "/api/me/licences" text-licence store-key)))
      (is (= 200 (status :post "/api/videos/report" {:url "https://youtu.be/dQw4w9WgXcQ" :candidates []} store-key)))
      (let [created (final-work! store-key t/record)]
        (is (= 200 (status :get (str "/api/works/" (:work-id created)))))))
    (testing "no key manages keys"
      (doseq [k [read-key store-key]]
        (is (= 403 (status :get "/api/me/keys" nil k)))
        (is (= 403 (status :post "/api/me/keys" {:name "x" :scopes ["store"]} k)))
        (is (= 403 (status :delete (str "/api/me/keys/" (random-uuid)) nil k)))))
    (testing "last use is recorded"
      (is (every? :last-used-at (get-in (call :get "/api/me/keys" nil session) [:json :keys]))))
    (testing "invalid input"
      (is (= 400 (status :post "/api/me/keys" {:name "x" :scopes ["admin"]} session)))
      (is (= 400 (status :post "/api/me/keys" {:name "x" :scopes []} session)))
      (is (= 400 (status :post "/api/me/keys" {:name " " :scopes ["read"]} session)))
      (is (= 401 (status :get "/api/me/works" nil "emk_unknown"))))))

(deftest key-revocation-and-isolation
  (let [a (login! "a@example.org")
        b (login! "b@example.org")
        {:keys [key id]} (new-key! a "store")]
    (testing "another account neither sees nor revokes it"
      (is (= [] (get-in (call :get "/api/me/keys" nil b) [:json :keys])))
      (is (= 404 (status :delete (str "/api/me/keys/" id) nil b)))
      (is (= 200 (status :get "/api/me/works" nil key))))
    (is (= 204 (status :delete (str "/api/me/keys/" id) nil a)))
    (is (= 401 (status :get "/api/me/works" nil key)))
    (is (= [] (get-in (call :get "/api/me/keys" nil a) [:json :keys])))
    (is (= 404 (status :delete (str "/api/me/keys/" id) nil a)))))

(deftest cors-allows-delete
  (let [r ((api/handler system) {:request-method :options :uri "/api/me/keys/x"
                                 :headers {"origin" "tauri://localhost"}})]
    (is (str/includes? (get-in r [:headers "Access-Control-Allow-Methods"]) "DELETE"))))

(deftest errors-have-the-contract-shape
  (is (= "The request is not valid." (get-in (call :post "/api/resolve" {:urls "x"}) [:json :error])))
  (let [r ((api/handler system) {:request-method :post :uri "/api/resolve"
                                 :headers {"content-type" "application/json"}
                                 :body (java.io.ByteArrayInputStream. (.getBytes "{nope"))})]
    (is (= 400 (:status r)))
    (is (str/includes? (slurp (:body r)) "\"error\""))))

;; ---- licences

(deftest presets
  (let [ls (get-in (call :get "/api/licences/presets") [:json :licences])]
    (is (= ["free-credit" "creator" "commercial" "exclusive"] (map :id ls)))
    (is (every? #(= ["preset" false 1 "text"] ((juxt :kind :reviewed :version :document-type) %)) ls))
    (is (= "http://test/api/licences/creator/versions/1/document" (:document-url (second ls))))
    (is (= (second ls) (:json (call :get "/api/licences/creator")) (:json (call :get "/api/licences/creator/versions/1"))))
    (testing "documents say that they are drafts"
      (doseq [{:keys [id]} ls]
        (let [r (call :get (str "/api/licences/" id "/versions/1/document"))]
          (is (= 200 (:status r)))
          (is (str/includes? (slurp (:body r)) "DRAFT")))))
    (is (= 404 (status :get "/api/licences/creator/versions/2")))
    (is (= 404 (status :get "/api/licences/nope")))
    (is (= 404 (status :get (str "/api/licences/" (random-uuid)))))))

(deftest published-preset-texts-never-change
  ;; Works and sales refer to these hashes. A changed text needs a new version, not a new hash here.
  (is (= {["free-credit" 1] "6605d82a7428baf59a8f0ec9b284864b8b9e64b26e922cac624c9774ea596158"
          ["creator" 1] "32f879b9fe30b657cb310b86e1ed36e7530376d6edc5f9620ff9a2c3ad4fa18f"
          ["commercial" 1] "6383af64a43ebf3d3a1e9506323b6de1667b1a377a2cc5516c78a9762d0916dc"
          ["exclusive" 1] "00377d1b752156e81db58665b6ebe7fb609b761af2b2b2eaaa52d590051d3cb4"}
         (into {} (map (juxt (juxt :id :version) :document-sha256)) licences/presets))))

(deftest custom-licence-versions
  (let [a (login! "a@example.org")
        v1 (:json (call :post "/api/me/licences" text-licence a))
        doc-uri #(str "/api/licences/" (:id v1) "/versions/" % "/document")
        v2 (:json (call :post (str "/api/me/licences/" (:id v1) "/versions")
                        (assoc (pdf-licence "%PDF-1.7 x") :name "Évil\"\r\nname") a))]
    (is (= {:version 1 :kind "custom" :reviewed false :name "My licence" :fields fields :document-type "text"}
           (select-keys v1 [:version :kind :reviewed :name :fields :document-type])))
    (is (= "791416415a7c0246330b328333b33893ffa5a6c8e10e3c0decaabfa0077c1ae6" (:document-sha256 v1)))
    (is (= [(:id v1) 2 "pdf"] ((juxt :id :version :document-type) v2)))
    (testing "version 1 stays as it was; the latest is version 2"
      (is (= v1 (:json (call :get (str "/api/licences/" (:id v1) "/versions/1")))))
      (is (= v2 (:json (call :get (str "/api/licences/" (:id v1))))))
      (is (= [v2] (get-in (call :get "/api/me/licences" nil a) [:json :licences]))))
    (testing "documents are downloads"
      (let [r1 (call :get (doc-uri 1))
            r2 (call :get (doc-uri 2))]
        (is (= "Be nice – always." (slurp (:body r1))))
        (is (= "%PDF-1.7 x" (slurp (:body r2))))
        (is (= {"Content-Type" "text/plain; charset=utf-8"
                "Content-Disposition" "attachment; filename=\"My licence-v1.txt\""
                "X-Content-Type-Options" "nosniff"}
               (:headers r1)))
        (is (= {"Content-Type" "application/pdf"
                "Content-Disposition" "attachment; filename=\"_vil___name-v2.pdf\""
                "X-Content-Type-Options" "nosniff"}
               (:headers r2)))
        (is (= 404 (status :get (doc-uri 3))))))))

(deftest bad-licence-uploads
  (let [a (login! "a@example.org")
        post #(status :post "/api/me/licences" % a)
        pdf-of-size (fn [n] (pdf-licence (str "%PDF-" (apply str (repeat (- n 5) "x")))))]
    (is (= 401 (status :post "/api/me/licences" text-licence)))
    (is (= 400 (post (pdf-licence "<html>"))) "not a PDF")
    (is (= 400 (post (assoc text-licence :document {:type "pdf" :base64 "%%%"}))))
    (is (= 400 (post (assoc text-licence :document {:type "text" :text "  "}))))
    (is (= 400 (post (assoc text-licence :document {:type "html" :text "x"}))))
    (is (= 400 (post (update text-licence :fields dissoc :exclusive))) "all fields are required")
    (is (= 400 (post (assoc-in text-licence [:fields :evil] true))))
    (is (= 400 (post (assoc text-licence :name "a\u0000b"))))
    (is (= 201 (post (pdf-of-size licences/max-document-bytes))) "exactly 5 MB")
    (is (= 413 (post (pdf-of-size (inc licences/max-document-bytes)))))))

(deftest custom-licences-belong-to-their-account
  (let [a (login! "a@example.org")
        b (login! "b@example.org")
        {:keys [id]} (:json (call :post "/api/me/licences" text-licence b))
        with-b (assoc t/record :licence {:id id :version 1})
        {:keys [work-id]} (final-work! a t/record)]
    (is (= [] (get-in (call :get "/api/me/licences" nil a) [:json :licences])))
    (is (= 404 (status :post (str "/api/me/licences/" id "/versions") text-licence a)))
    (is (= 422 (status :post "/api/works" with-b a)))
    (is (= 422 (status :put (str "/api/works/" work-id) with-b a)))
    (is (= 201 (status :post "/api/works" with-b b)))
    (is (= 1 (get-in (call :get (str "/api/licences/" id)) [:json :version])) "readable by anyone, unchanged")))

;; ---- licence in the work record

(deftest canonical-json
  (let [canonical #(String. ^bytes (#'works/canonical %) "UTF-8")]
    (testing "records without a licence keep the bytes they had before licences existed"
      (is (= "{\"artist\":\"Ä\",\"contact\":\"c\",\"isrc\":\"DEA123456789\",\"license\":\"free\",\"links\":[\"https://b\",\"https://a\"],\"title\":\"T\"}"
             (canonical {:title "T" :links ["https://b" "https://a"] :license "free" :isrc "DEA123456789"
                         :contact "c" :artist "Ä"})))
      (doseq [r [t/record {:artist "a" :title "t"} {:title "t" :artist "a" :links [] :contact ""}]]
        (is (= (String. (jsonista.core/write-value-as-bytes (into (sorted-map) r)) "UTF-8") (canonical r)))))
    (testing "the nested licence is sorted too, whatever the key order"
      (let [entries [[:version 1] [:id "creator"] [:document-sha256 "ab"]]]
        (is (= #{"{\"artist\":\"a\",\"licence\":{\"document-sha256\":\"ab\",\"id\":\"creator\",\"version\":1},\"title\":\"t\"}"}
               (set (for [es [entries (reverse entries) (cons (last entries) (butlast entries))]
                          :let [l (apply array-map (mapcat identity es))]
                          r [(array-map :title "t" :licence l :artist "a") (array-map :licence l :artist "a" :title "t")]]
                      (canonical r)))))))))

(deftest licence-in-the-work-record
  (let [a (login! "a@example.org")
        {:keys [id document-sha256] :as mine} (:json (call :post "/api/me/licences" text-licence a))
        {:keys [work-id payload-hex]} (final-work! a (assoc t/record :licence {:version 1 :id id}))
        view #(:json (call :get (str "/api/works/" work-id)))]
    (is (= {:id id :version 1 :document-sha256 document-sha256} (get-in (view) [:record :licence])))
    (is (= mine (:licence (view))))
    (testing "the timestamped bytes contain the licence and its document hash"
      (is (= (str "{\"artist\":\"Test Artist\",\"licence\":{\"document-sha256\":\"" document-sha256 "\",\"id\":\"" id
                  "\",\"version\":1},\"links\":[\"https://example.org\"],\"title\":\"Song\"}")
             (String. ^bytes (works/record-bytes ds (parse-long work-id) 1) "UTF-8"))))
    (testing "a new licence version does not change the work"
      (is (= 201 (status :post (str "/api/me/licences/" id "/versions") (pdf-licence "%PDF-2") a)))
      (is (= mine (:licence (view)))))
    (testing "lookup carries the licence"
      (is (= mine (get-in (call :post "/api/lookup" {:candidates [payload-hex]}) [:json :work :licence]))))
    (testing "a record can be sent back as it was read; a wrong hash is refused"
      (is (= 200 (status :put (str "/api/works/" work-id) (:record (view)) a)))
      (is (= 422 (status :put (str "/api/works/" work-id)
                         (assoc-in (:record (view)) [:licence :document-sha256] (apply str (repeat 64 "0"))) a))))
    (testing "presets work for everyone; unknown versions do not"
      (is (= 200 (status :put (str "/api/works/" work-id) (assoc t/record :licence {:id "creator" :version 1}) a)))
      (is (= "creator" (get-in (view) [:licence :id])))
      (is (= 422 (status :put (str "/api/works/" work-id) (assoc t/record :licence {:id "creator" :version 9}) a))))
    (testing "without a licence, also with the old free text"
      (is (= 200 (status :put (str "/api/works/" work-id) (assoc t/record :license "ask me") a)))
      (is (= [nil "ask me"] ((juxt :licence (comp :license :record)) (view)))))))

;; ---- resolve and video reports

(deftest youtube-links
  (let [id "dQw4w9WgXcQ"]
    (doseq [url ["https://www.youtube.com/watch?v=dQw4w9WgXcQ"
                 "http://youtube.com/watch?v=dQw4w9WgXcQ"
                 "https://m.youtube.com/watch?app=desktop&v=dQw4w9WgXcQ&t=42s"
                 "https://www.youtube.com/watch?list=PL123&index=2&v=dQw4w9WgXcQ#t=3"
                 "https://www.youtube.com/watch?v=dQw4w9WgXcQ&title=a|b {c}"
                 "https://music.youtube.com/watch?v=dQw4w9WgXcQ&si=abc"
                 "https://youtu.be/dQw4w9WgXcQ"
                 "https://youtu.be/dQw4w9WgXcQ?si=xyz&t=10"
                 "https://www.youtube.com/shorts/dQw4w9WgXcQ?feature=share"
                 "https://youtube.com/shorts/dQw4w9WgXcQ/"
                 "https://www.youtube.com/embed/dQw4w9WgXcQ?rel=0"
                 "https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"
                 "https://www.youtube.com/live/dQw4w9WgXcQ"
                 "  HTTPS://WWW.YouTube.com/watch?v=dQw4w9WgXcQ\n"
                 "youtu.be/dQw4w9WgXcQ"
                 "www.youtube.com/watch?v=dQw4w9WgXcQ"]]
      (is (= id (videos/video-id url)) url))
    (doseq [url ["" "x" "dQw4w9WgXcQ"
                 "https://www.youtube.com/" "https://www.youtube.com/watch" "https://www.youtube.com/watch?v="
                 "https://www.youtube.com/watch?v=short" "https://www.youtube.com/watch?v=dQw4w9WgXcQQ"
                 "https://www.youtube.com/watch?xv=dQw4w9WgXcQ"
                 "https://www.youtube.com/@artist" "https://www.youtube.com/playlist?list=PL123"
                 "https://www.youtube.com/embed/videoseries?list=PL123"
                 "https://www.youtube.com/embed/live_stream?channel=UC1"
                 "https://evil.example/watch?v=dQw4w9WgXcQ"
                 "https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ"
                 "https://youtube.com@evil.example/watch?v=dQw4w9WgXcQ"
                 "https://notyoutu.be/dQw4w9WgXcQ"
                 "ftp://youtu.be/dQw4w9WgXcQ" "javascript:alert(1)"]]
      (is (nil? (videos/video-id url)) url))))

(defn- resolve-one [url] (first (get-in (call :post "/api/resolve" {:urls [url]}) [:json :results])))

(def url "https://www.youtube.com/watch?v=dQw4w9WgXcQ")

(def other-fingerprint (vec (repeat 70 0x55555555)))

(deftest report-and-resolve
  (let [a (login! "a@example.org")
        {:keys [work-id payload-hex]} (final-work! a (assoc t/record :licence {:id "creator" :version 1}))
        second-work (final-work! a (assoc t/record :title "Second"))
        report (fn [body] (:json (call :post "/api/videos/report" (merge {:url url :candidates []} body) a)))]
    (is (= {:url url :video-id "dQw4w9WgXcQ" :status "unknown" :checked-at nil :matches []} (resolve-one url)))
    (is (= 401 (status :post "/api/videos/report" {:url url :candidates [payload-hex]})))
    (is (= 400 (status :post "/api/videos/report" {:url "https://example.org" :candidates []} a)))
    (testing "invented payloads are no match"
      (is (= "no-mark" (:status (report {:candidates [(apply str (repeat 24 "1")) "zz"]}))))
      (is (= ["no-mark" []] ((juxt :status :matches) (resolve-one url))))
      (is (string? (:checked-at (resolve-one url)))))
    (testing "a real one is"
      (let [e (report {:candidates ["ffff" payload-hex payload-hex] :fingerprint (subvec t/fingerprint 50 120)})]
        (is (= "detected" (:status e)))
        (is (= [{:earmark-id work-id :work-id work-id :artist "Test Artist" :title "Song" :audio "verified"
                 :reported-by "desktop-app" :revoked false :licence (:json (call :get "/api/licences/creator"))
               :licences []}]
               (:matches e)))
        (is (= (assoc e :url "https://youtu.be/dQw4w9WgXcQ?si=x") (resolve-one "https://youtu.be/dQw4w9WgXcQ?si=x")))
        (testing "a later no-mark or weaker report changes nothing"
          (is (= e (report {})))
          (is (= (:matches e) (:matches (report {:candidates [payload-hex] :fingerprint other-fingerprint}))))
          (is (= (:matches e) (:matches (report {:candidates [payload-hex]})))))))
    (testing "several tracks in one video"
      (is (= #{["Song" "verified"] ["Second" "audio-differs"]}
             (set (map (juxt :title :audio)
                       (:matches (report {:candidates [payload-hex (:payload-hex second-work)]
                                          :fingerprint other-fingerprint})))))))
    (testing "the licence is read when resolving"
      (call :put (str "/api/works/" work-id) (assoc t/record :licence {:id "commercial" :version 1}) a)
      (is (= #{"commercial" nil} (set (map #(get-in % [:licence :id]) (:matches (resolve-one url)))))))
    (testing "input order, duplicates and invalid links"
      (let [urls [url "nonsense" "https://youtu.be/aaaaaaaaaaa" url]]
        (is (= (map vector urls ["detected" "invalid-url" "unknown" "detected"])
               (map (juxt :url :status) (get-in (call :post "/api/resolve" {:urls urls}) [:json :results]))))))
    (is (= 200 (status :post "/api/resolve" {:urls (repeat 100 url)})))
    (is (= 400 (status :post "/api/resolve" {:urls (repeat 101 url)})))))

(deftest matches-per-video-are-limited
  (let [a (login! "a@example.org")
        hexes (mapv (fn [i] (:payload-hex (final-work! a (assoc t/record :title (str i))))) (range 24))
        report #(call :post "/api/videos/report" {:url url :candidates %} a)]
    (is (= 20 (count (get-in (report hexes) [:json :matches]))) "from one report")
    (report (drop 20 hexes))
    (is (= 20 (count (:matches (resolve-one url)))) "and in the answer")
    (testing "a later report by somebody else is not crowded out"
      (let [b (login! "b@example.org")
            {:keys [work-id payload-hex]} (final-work! b (assoc t/record :title "The real one"))]
        (call :post "/api/videos/report" {:url url :candidates [payload-hex]} b)
        (is (some #{work-id} (map :work-id (:matches (resolve-one url)))))))))

(deftest pending-works-are-not-reported
  (let [a (login! "a@example.org")
        {:keys [payload-hex]} (:json (call :post "/api/works" t/record a))]
    (is (= "no-mark" (get-in (call :post "/api/videos/report" {:url url :candidates [payload-hex]} a) [:json :status])))))

(deftest purchase-ids-in-videos
  (testing "lookup resolves a purchase ID to its work and adds :purchase"
    (let [a (login! "a@example.org")
          {:keys [work-id payload-hex]} (final-work! a (assoc t/record :licence {:id "creator" :version 1}))
          layout (payload/layouts :earmark)
          purchase-id 4242
          purchase-hex (payload/encode layout (:secret system) purchase-id)
          licence (licences/licence system "commercial" 1)
          revoked (atom false)
          plain works/lookup]
      (with-redefs [works/lookup (fn [sys candidates fingerprint]
                                   (if (= [purchase-hex] candidates)
                                     (assoc (plain sys [payload-hex] fingerprint)
                                            :purchase {:id (str purchase-id) :licence licence :revoked @revoked})
                                     (plain sys candidates fingerprint)))]
        (let [match #(-> % :matches first (select-keys [:earmark-id :work-id :revoked :licence]) (update :licence :id))]
          (is (= {:earmark-id "4242" :work-id work-id :revoked false :licence "commercial"}
                 (match (:json (call :post "/api/videos/report" {:url url :candidates [purchase-hex]} a)))))
          (reset! revoked true)
          (is (= {:earmark-id "4242" :work-id work-id :revoked true :licence "commercial"}
                 (match (resolve-one url)))))))))
