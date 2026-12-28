(ns wm.jobs-test
  "The marking queue with a fake engine, through the ring handler. Tests act as the worker by calling
  run-next!, except where the worker itself is the subject."
  (:require [clojure.java.io :as io]
            [clojure.string :as str]
            [clojure.test :refer [deftest is testing use-fixtures]]
            [jsonista.core :as json]
            [wm.api :as api]
            [wm.api-test :as t]
            [wm.db :as db]
            [wm.jobs :as jobs]
            [wm.main :as main]
            [wm.purchases-test :as pt]
            [wm.uploads :as uploads])
  (:import (java.nio.file Files)
           (java.nio.file.attribute FileAttribute PosixFilePermissions)
           (java.util.concurrent Semaphore)))

(defn- fake-embed [in out payload]
  (let [text (str "MARKED " payload " " (slurp in))]
    (spit out text)
    {:verified true :fingerprint t/fingerprint :duration 12.5
     :sha256 (subs (str (format "%08x" (hash text)) (apply str (repeat 64 "0"))) 0 64)}))

(defn- fake-preview [in out]
  (spit out (str "PREVIEW " (slurp in)))
  {:duration 12.5 :peaks [0.1 1.0]})

(defn with-queue
  [t]
  (let [dir (.toFile (Files/createTempDirectory "wm-jobs-test" (make-array FileAttribute 0)))]
    (try
      (with-redefs [t/system (merge t/system (jobs/make-queue dir)
                                    {:embed-lock (Semaphore. 1) :embed fake-embed :preview fake-preview})]
        (t))
      (finally (uploads/delete-tree dir)))))

(use-fixtures :each t/reset-db with-queue)

(defn submit!
  ([uri session] (submit! uri session "audio"))
  ([uri session ^String data]
   (let [[path query] (str/split uri #"\?" 2)
         r ((api/handler t/system) {:request-method :post :uri path :query-string query
                                    :headers {"content-type" "audio/wav" "authorization" (str "Bearer " session)}
                                    :body (io/input-stream (.getBytes data))})]
     (assoc r :json (json/read-value (slurp (:body r)) json/keyword-keys-object-mapper)))))

(defn new-work! [session] (:json (t/call :post "/api/works" t/record session)))

(defn work-job!
  "Queues a job for a new work and returns its id."
  [session]
  (get-in (submit! (str "/api/works/" (:work-id (new-work! session)) "/jobs") session) [:json :id]))

(defn job [id session] (:json (t/call :get (str "/api/jobs/" id) nil session)))

(defn files-on-disk []
  (->> (file-seq (:jobs-dir t/system)) (filter #(.isFile ^java.io.File %)) (map #(.getName ^java.io.File %)) set))

(defn- wait-until [f]
  (loop [n 0] (cond (f) true (< n 200) (do (Thread/sleep 50) (recur (inc n))) :else false)))

(deftest work-job
  (let [session (t/login! "a@example.org")
        {:keys [work-id payload-hex]} (new-work! session)
        r (submit! (str "/api/works/" work-id "/jobs?name=My%20Song.wav&format=wav&preview=true") session)
        id (get-in r [:json :id])
        uri (str "/api/jobs/" id)]
    (is (= 202 (:status r)))
    (is (= {:id id :status "queued" :error nil :files [] :duration nil :peaks nil} (:json r) (job id session)))
    (is (= "rwx------" (PosixFilePermissions/toString
                        (Files/getPosixFilePermissions (.toPath ^java.io.File (:jobs-dir t/system))
                                                       (make-array java.nio.file.LinkOption 0)))))
    (testing "nothing to fetch and not public before it ran"
      (is (= 404 (:status (t/call :get (str uri "/files/marked") nil session))))
      (is (= 404 (:status (t/call :get (str "/api/works/" work-id))))))
    (testing "one open job per work"
      (is (= 409 (:status (submit! (str "/api/works/" work-id "/jobs") session)))))
    (is (= :done (jobs/run-next! t/system)))
    (is (nil? (jobs/run-next! t/system)))
    (is (= {:id id :status "done" :error nil :files ["marked" "preview"] :duration 12.5 :peaks [0.1 1.0]} (job id session)))
    (is (= #{"marked.wav" "preview.mp3"} (files-on-disk)) "the input is gone")
    (testing "results"
      (let [m (t/call :get (str uri "/files/marked") nil session)
            p (t/call :get (str uri "/files/preview") nil session)]
        (is (= (str "MARKED " payload-hex " audio") (slurp (:body m))))
        (is (= ["audio/wav" "attachment; filename=\"My Song.marked.wav\""]
               (map (:headers m) ["Content-Type" "Content-Disposition"])))
        (is (= ["audio/mpeg" "attachment; filename=\"My Song.preview.mp3\""]
               (map (:headers p) ["Content-Type" "Content-Disposition"])))))
    (testing "the work is registered, and not marked a second time"
      (is (= 200 (:status (t/call :get (str "/api/works/" work-id)))))
      (is (= 409 (:status (submit! (str "/api/works/" work-id "/jobs") session)))))
    (testing "other accounts see nothing"
      (let [other (t/login! "b@example.org")]
        (is (= [404 404 404 404]
               [(:status (t/call :get uri nil other))
                (:status (t/call :get (str uri "/files/marked") nil other))
                (:status (t/call :delete uri nil other))
                (:status (submit! (str "/api/works/" (:work-id (new-work! session)) "/jobs") other))]))
        (is (= 401 (:status (t/call :get uri))))))
    (testing "delete"
      (is (= 204 (:status (t/call :delete uri nil session))))
      (is (= #{} (files-on-disk)))
      (is (= [404 404] [(:status (t/call :get uri nil session)) (:status (t/call :delete uri nil session))])))))

(deftest purchase-job
  (let [session (t/login! "shop@example.org")
        work-id (pt/final-work! session)
        {pid :id} (:json (pt/buy! work-id "b" pt/creator session))
        uri (str "/api/purchases/" pid "/jobs?name=x.wav")
        id (get-in (submit! uri session) [:json :id])]
    (is (= 404 (:status (submit! uri (t/login! "other@example.org")))))
    (is (= :done (jobs/run-next! t/system)))
    (is (= [["marked"] nil] ((juxt :files :peaks) (job id session))))
    (is (= (str "MARKED " (pt/purchase-payload pid) " audio")
           (slurp (:body (t/call :get (str "/api/jobs/" id "/files/marked") nil session)))))
    (testing "can be marked again, but not once revoked; a revocation also stops a waiting job"
      (let [again (get-in (submit! uri session) [:json :id])]
        (t/call :post (str "/api/purchases/" pid "/revoke") nil session)
        (is (= 409 (:status (submit! uri session))))
        (is (= :failed (jobs/run-next! t/system)))
        (is (= "This purchase was revoked." (:error (job again session))))))))

(deftest failures
  (let [session (t/login! "a@example.org")
        fails (fn [changes uri-query]
                (let [{:keys [work-id]} (new-work! session)
                      id (get-in (submit! (str "/api/works/" work-id "/jobs" uri-query) session) [:json :id])]
                  (is (= :failed (jobs/run-next! (merge t/system changes))))
                  (is (= 404 (:status (t/call :get (str "/api/works/" work-id)))) "the work stays unregistered")
                  (is (= #{} (files-on-disk)))
                  (let [j (job id session)]
                    (is (= ["failed" [] nil] ((juxt :status :files :peaks) j)))
                    (:error j))))]
    (is (= "Could not mark this file: unsupported format"
           (fails {:embed (fn [& _] (throw (ex-info "x" {:error "unsupported format"})))} "")))
    (is (str/includes? (fails {:embed (fn [_ out _] (spit out "x") {:verified false})} "") "could not be read back"))
    (testing "missing preview command: no function, and the real CLI's usage error"
      (is (= "This server cannot write previews." (fails {:preview nil} "?preview=true")))
      (let [old-wmark (doto (java.io.File/createTempFile "old-wmark" ".sh")
                        (spit "#!/bin/sh\necho '{\"error\":\"usage: wmark embed ...\"}'\nexit 1\n")
                        (.setExecutable true))]
        (is (= "Could not write the preview: the installed wmark has no preview command, it needs an update"
               (fails {:preview (partial main/wmark-preview (str old-wmark))} "?preview=true")))
        (.delete old-wmark)))
    (testing "bad uploads leave nothing behind"
      (let [{:keys [work-id]} (new-work! session)
            uri (str "/api/works/" work-id "/jobs")]
        (is (= 400 (:status (submit! uri session ""))))
        (is (= 400 (:status (submit! (str uri "?format=mp3") session))))
        (with-redefs [uploads/max-bytes 3]
          (is (= 413 (:status (submit! uri session "1234")))))
        (with-redefs [jobs/min-free-bytes Long/MAX_VALUE]
          (is (= 503 (:status (submit! uri session)))))
        (is (= #{} (files-on-disk)))
        (is (= 202 (:status (submit! uri session))) "and do not block the work")))))

(deftest limit-per-account
  (let [session (t/login! "a@example.org")
        works (vec (repeatedly 12 #(:work-id (new-work! session))))
        answers (mapv deref (mapv #(future (submit! (str "/api/works/" % "/jobs") session)) works))
        ids (keep #(get-in % [:json :id]) answers)]
    (is (= {202 jobs/max-held-per-account 429 (- 12 jobs/max-held-per-account)} (frequencies (map :status answers))))
    (is (string? (work-job! (t/login! "b@example.org"))) "others are not affected")
    (testing "finished jobs count until they are deleted"
      (is (= :done (jobs/run-next! t/system)))
      (is (nil? (work-job! session)))
      (t/call :delete (str "/api/jobs/" (first ids)) nil session)
      (is (string? (work-job! session))))))

(deftest restart-recovery
  (let [session (t/login! "a@example.org")
        crashing (assoc t/system :embed (fn [_ out _] (spit out "half") (throw (Error. "killed"))))
        id (work-job! session)]
    (testing "cut off while running: the next server process runs it again"
      (is (= :interrupted (jobs/run-next! crashing)))
      (is (= "running" (:status (job id session))))
      (db/q1 t/ds ["INSERT INTO jobs (account_id, kind, earmark_id, format, preview)
                    SELECT account_id, 'work', 1, 'flac', false FROM jobs"])
      (let [stop (jobs/start! t/system)]
        (try
          (is (wait-until #(= "done" (:status (job id session)))))
          (is (= 0 (:n (db/q1 t/ds ["SELECT count(*) AS n FROM jobs WHERE status = 'uploading'"]))) "cut-off upload")
          (testing "the idle worker picks up a new job at once"
            (let [t0 (System/nanoTime) id (work-job! session)]
              (is (wait-until #(= "done" (:status (job id session)))))
              (is (< (/ (- (System/nanoTime) t0) 1e9) 2.0))))
          (finally (stop)))))
    (testing "gives up after the attempt limit and goes on with the next job"
      (let [bad (work-job! session)]
        (dotimes [_ jobs/max-attempts] (is (= :interrupted (jobs/run-next! crashing))))
        (let [good (work-job! session)]
          (is (= :done (jobs/run-next! t/system)))
          (is (= ["failed" "done"] (map #(:status (job % session)) [bad good])))
          (is (str/includes? (:error (job bad session)) "interrupted 3 times")))))))

(deftest registered-meanwhile
  (let [session (t/login! "a@example.org")
        finalize! (fn [work-id sha]
                    (t/call :post (str "/api/works/" work-id "/finalize")
                            {:fingerprint t/fingerprint :audio-sha256 sha} session))]
    (testing "crash between registering and finishing the job: the retry succeeds"
      (let [{:keys [work-id payload-hex]} (new-work! session)
            id (get-in (submit! (str "/api/works/" work-id "/jobs") session) [:json :id])
            in (doto (java.io.File/createTempFile "wm-in" ".wav") (spit "audio"))]
        (finalize! work-id (:sha256 (fake-embed in in payload-hex)))
        (.delete in)
        (is (= :done (jobs/run-next! t/system)))
        (is (= "done" (:status (job id session))))))
    (testing "registered with another file while the job waited"
      (let [{:keys [work-id]} (new-work! session)
            id (get-in (submit! (str "/api/works/" work-id "/jobs") session) [:json :id])]
        (finalize! work-id (apply str (repeat 64 "c")))
        (is (= :failed (jobs/run-next! t/system)))
        (is (str/includes? (:error (job id session)) "another file"))))))

(deftest deleted-while-running
  (let [session (t/login! "a@example.org")
        {:keys [work-id]} (new-work! session)
        id (get-in (submit! (str "/api/works/" work-id "/jobs") session) [:json :id])
        embed (fn [in out payload]
                (let [rep (fake-embed in out payload)]
                  (is (= 204 (:status (t/call :delete (str "/api/jobs/" id) nil session))))
                  rep))]
    (jobs/run-next! (assoc t/system :embed embed))
    (is (= #{} (files-on-disk)))
    (is (= 404 (:status (t/call :get (str "/api/works/" work-id)))) "not registered")))

(deftest not-deleted-while-being-registered
  (let [session (t/login! "a@example.org")
        id (work-job! session)
        delete #(:status (t/call :delete (str "/api/jobs/" id) nil session))]
    (with-redefs [t/system (assoc t/system :tsa-stamp (fn [_] (is (= 204 (delete))) (throw (ex-info "no timestamp" {}))))]
      (is (= :done (jobs/run-next! t/system))))
    (is (= "done" (:status (job id session))) "the only file with this ID is still there")
    (is (contains? (files-on-disk) "marked.flac"))
    (is (= 204 (delete)))
    (is (= #{} (files-on-disk)))))

(deftest not-deleted-after-a-crash-during-registration
  (let [session (t/login! "a@example.org")
        id (work-job! session)]
    ;; Registered, but the server stopped before the job was done; it is queued again after the start.
    (is (= :done (jobs/run-next! t/system)))
    (db/q1 (:ds t/system) ["UPDATE jobs SET status = 'queued', registering = false WHERE id = ?" (parse-uuid id)])
    (is (= 204 (:status (t/call :delete (str "/api/jobs/" id) nil session))))
    (is (= "queued" (:status (job id session))))))

(deftest slow-upload-through-the-route
  (let [session (t/login! "a@example.org")
        uri (str "/api/works/" (:work-id (new-work! session)) "/jobs")]
    (with-redefs [uploads/too-slow? (constantly true)]
      (let [r (submit! uri session)]
        (is (= 408 (:status r)))
        (is (string? (get-in r [:json :error])))))
    (is (= 202 (:status (submit! uri session))) "the place is free again")))

(deftest one-engine-process-at-a-time
  (let [dir (.toFile (Files/createTempDirectory "wm-engine" (make-array FileAttribute 0)))
        script (io/file dir "engine.sh")
        lock (io/file dir "lock")]
    (try
      (spit script (str "#!/bin/sh\nmkdir '" lock "' || { echo '{\"error\":\"two at once\"}'; exit 1; }\n"
                        "sleep 0.2; rmdir '" lock "'; echo '{\"candidates\":[],\"fingerprint\":[]}'\n"))
      (.setExecutable script true)
      (is (= (repeat 4 {:candidates [] :fingerprint []})
             (mapv deref (mapv (fn [_] (future (main/wmark-detect (str script) "x"))) (range 4)))))
      (finally (uploads/delete-tree dir)))))

(deftest temporary-failures-say-so
  (let [session (t/login! "a@example.org")
        failed-with (fn [data]
                      (let [id (work-job! session)]
                        (with-redefs [t/system (assoc t/system :embed (fn [& _] (throw (ex-info "x" data))))]
                          (is (= :failed (jobs/run-next! t/system))))
                        (select-keys (job id session) [:status :retry :limit])))]
    (is (= {:status "failed" :retry false :limit nil} (failed-with {:error "not audio"})))
    (is (= {:status "failed" :retry true :limit nil} (failed-with {:error "is not reachable" :retry true})))
    (is (= {:status "failed" :retry false :limit "works"}
           (failed-with {:error "The Free plan includes 10" :extra {:limit "works"}})))))

(deftest lock-shared-with-embed-call
  (let [session (t/login! "a@example.org")
        id (work-job! session)
        embed-call #(submit! (str "/api/works/" (:work-id (new-work! session)) "/embed") session)]
    (testing "/embed is refused while a job runs"
      (let [seen (atom nil)]
        (jobs/run-next! (assoc t/system :embed (fn [& args] (reset! seen (:status (embed-call))) (apply fake-embed args))))
        (is (= 429 @seen))
        (is (= "done" (:status (job id session))))))
    (testing "a job waits while /embed runs"
      (let [id (work-job! session)
            lock ^Semaphore (:embed-lock t/system)]
        (.acquire lock)
        (let [run (future (jobs/run-next! t/system))]
          (is (= :waiting (deref run 300 :waiting)))
          (is (= "queued" (:status (job id session))))
          (.release lock)
          (is (= :done (deref run 5000 :timeout))))))))

(deftest expiry
  (let [session (t/login! "a@example.org")
        age! (fn [id column hours]
               (db/q1 t/ds [(str "UPDATE jobs SET " column " = now() - make_interval(hours => ?::int) WHERE id = ?")
                            hours (parse-uuid id)]))
        status #(:status (t/call :get (str "/api/jobs/" %) nil session))
        [old fresh] (doall (repeatedly 2 #(let [id (work-job! session)] (jobs/run-next! t/system) id)))
        stuck (work-job! session)
        orphan (doto (io/file (:jobs-dir t/system) (str (random-uuid))) .mkdirs)
        young-orphan (doto (io/file (:jobs-dir t/system) (str (random-uuid))) .mkdirs)
        unrelated (doto (io/file (:jobs-dir t/system) "unrelated") .mkdirs)]
    (doseq [^java.io.File f [orphan unrelated]] (.setLastModified f (- (System/currentTimeMillis) (* 25 3600 1000))))
    (age! old "finished_at" 25)
    (age! fresh "finished_at" 23)
    (age! stuck "created_at" 25)
    (spit (io/file (:jobs-dir t/system) fresh "input.audio") "left by a crash")
    (jobs/sweep! t/system)
    (is (= [404 200] (map status [old fresh])))
    (is (= "failed" (:status (job stuck session))) "waited longer than a day")
    (is (= #{"marked.flac"} (files-on-disk)))
    (is (= [false true true] (map #(.exists ^java.io.File %) [orphan young-orphan unrelated])))))
