(ns wm.jobs
  "Marking queue: uploads wait on disk, one worker marks them, the owner fetches the results.
  Analyses (wm.analysis) wait in the same queue, behind all marking jobs.

  Rows live in Postgres, audio in (:jobs-dir system)/<job id>/: input.<ext>, marked.<flac|wav>,
  preview.mp3. The input goes as soon as the job ends, everything else on DELETE or after 24 h.
  A server process runs exactly one worker, and one database has one server process: a job found
  'running' while the worker is idle was therefore cut off (crash, restart) and is run again."
  (:require [clojure.java.io :as io]
            [clojure.string :as str]
            [next.jdbc :as jdbc]
            [wm.analysis :as analysis]
            [wm.db :as db]
            [wm.plans :as plans]
            [wm.uploads :as uploads]
            [wm.works :as works])
  (:import (java.io File)
           (java.nio.file Files)
           (java.nio.file.attribute FileAttribute PosixFilePermissions)
           (java.util.concurrent Executors Semaphore TimeUnit)))

(def max-attempts 3)

(def max-held-per-account
  "Jobs of one account that may have files on the server at the same time, finished ones included."
  5)

(def min-free-bytes uploads/min-free-bytes)

(def ^:private poll-seconds 5)

(defn make-queue
  "The queue's part of the system map. Creates the private directory."
  [dir]
  (let [path (.toPath (io/file dir))]
    (Files/createDirectories path (make-array FileAttribute 0))
    (Files/setPosixFilePermissions path (PosixFilePermissions/fromString "rwx------"))
    {:jobs-dir (.toFile path)
     ;; Released on submit, so the idle worker starts at once instead of at its next poll.
     :jobs-wake (Semaphore. 0)}))

;; Files

(defn- job-dir ^File [{:keys [jobs-dir]} id] (io/file jobs-dir (str id)))

(defn- input-file ^File [system {:keys [id name]}]
  (io/file (job-dir system id) (str "input." (uploads/safe-ext name))))

(defn- marked-file ^File [system {:keys [id format]}]
  (io/file (job-dir system id) (str "marked." format)))

(defn- preview-file ^File [system {:keys [id]}]
  (io/file (job-dir system id) "preview.mp3"))

(defn- delete-files! [system id] (uploads/delete-tree (job-dir system id)))

;; Submitting

(defn view
  [{:keys [id kind status error preview duration peaks analysis retry plan-limit]}]
  (let [done? (= "done" status)
        analysis? (= "analysis" kind)]
    (cond-> {:id (str id)
             :status status
             :error error
             :files (if (and done? (not analysis?)) (cond-> ["marked"] preview (conj "preview")) [])
             :duration (when done? duration)
             :peaks (when done? peaks)}
      (= "failed" status) (assoc :retry (boolean retry) :limit plan-limit)
      (and done? analysis?) (assoc :analysis analysis))))

(defn- target-error
  "Why this account cannot mark with this ID (or analyse this work) now, or nil. Throws the 402 of
  wm.plans."
  [{:keys [ds] :as system} account-id kind earmark-id]
  (case kind
    "work" (case (:status (db/q1 ds ["SELECT status FROM works WHERE id = ? AND account_id = ?"
                                     earmark-id account-id]))
             nil :not-found
             "final" :already-final
             (plans/check-work! system ds account-id))
    "purchase" (let [p (db/q1 ds ["SELECT p.revoked_at FROM purchases p JOIN works w ON w.id = p.work_id
                                   WHERE p.id = ? AND w.account_id = ?" earmark-id account-id])]
                 (cond (nil? p) :not-found
                       (:revoked-at p) :revoked))
    "analysis" (when-not (db/q1 ds ["SELECT 1 AS x FROM works WHERE id = ? AND account_id = ?" earmark-id account-id])
                 :not-found)))

(defn- reserve!
  "Row for an upload that is about to be written: {:id uuid} or {:error ...}."
  [{:keys [ds]} account-id {:keys [kind earmark-id format name preview]}]
  (jdbc/with-transaction [tx ds]
    ;; Uploads of one account wait for each other here, so the limit holds under concurrency.
    (db/q1 tx ["SELECT id FROM accounts WHERE id = ? FOR UPDATE" account-id])
    (if (<= max-held-per-account
            ;; Finished analyses have no files.
            (:n (db/q1 tx ["SELECT count(*) AS n FROM jobs WHERE account_id = ? AND status <> 'failed'
                              AND NOT (kind = 'analysis' AND status = 'done')" account-id])))
      {:error :too-many-jobs}
      (or (db/q1 tx ["INSERT INTO jobs (account_id, kind, earmark_id, format, name, preview)
                      VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING RETURNING id"
                     account-id kind earmark-id format name (boolean preview)])
          {:error :job-open}))))

(defn- write-input!
  "Stores the upload and queues the job; removes both again if that fails."
  [{:keys [ds jobs-wake] :as system} id name body]
  (let [queued (volatile! nil)]
    (try
      (let [in (input-file system {:id id :name name})]
        (io/make-parents in)
        (if-let [error (uploads/receive! body in)]
          {:error error}
          (do (vreset! queued (db/q1 ds ["UPDATE jobs SET status = 'queued' WHERE id = ? RETURNING *" id]))
              (when-not @queued (throw (ex-info "the upload took too long and was swept" {})))
              (.release ^Semaphore jobs-wake)
              {:job (view @queued)})))
      (finally
        (when-not @queued
          (delete-files! system id)
          (db/q1 ds ["DELETE FROM jobs WHERE id = ?" id]))))))

(defn submit!
  "Takes an upload into the queue. target: {:kind \"work\"|\"purchase\"|\"analysis\" :earmark-id :format :name :preview}.
  Returns {:job view} or {:error :not-found | :already-final | :revoked | :job-open | :too-many-jobs |
  :disk-full | :empty | :too-large}."
  [{:keys [jobs-dir] :as system} account-id {:keys [kind earmark-id] :as target} body]
  (let [target (update target :name #(some-> % (str/replace "\u0000" "")))]
    (if-let [error (or (target-error system account-id kind earmark-id)
                       (when (nil? body) :empty)
                       (when (< (.getUsableSpace ^File jobs-dir) min-free-bytes) :disk-full))]
      {:error error}
      (let [{:keys [id error]} (reserve! system account-id target)]
        (if error
          {:error error}
          (write-input! system id (:name target) body))))))

;; Owner's access

(defn- own
  [ds account-id id]
  (db/q1 ds ["SELECT * FROM jobs WHERE id = ? AND account_id = ? AND status <> 'uploading'" id account-id]))

(defn own-view
  [{:keys [ds]} account-id id]
  (some-> (own ds account-id id) view))

(defn result-file
  "{:file :content-type :filename} of a finished job, or nil. which: \"marked\" | \"preview\"."
  [{:keys [ds] :as system} account-id id which]
  (when-let [{:keys [format name] :as job} (own ds account-id id)]
    (when (some #{which} (:files (view job)))
      (let [[file content-type suffix]
            (case which
              "marked" [(marked-file system job) (str "audio/" format) (str "marked." format)]
              "preview" [(preview-file system job) "audio/mpeg" "preview.mp3"])]
        (when (.exists ^File file)
          {:file file :content-type content-type :filename (uploads/download-name name suffix)})))))

(defn delete!
  "Removes files and row; true if the account had this job. A running engine is not stopped, but its
  result is thrown away and the work stays unregistered. Once the work is (being) registered the job
  stays until it has finished: its marked file is the only one with this ID."
  [{:keys [ds] :as system} account-id id]
  (when (own ds account-id id)
    ;; Files without a row (a crash in between) are removed by sweep!.
    (when (db/q1 ds ["DELETE FROM jobs j WHERE id = ?
                        AND NOT (kind = 'work' AND status IN ('queued', 'running')
                                 AND (registering OR EXISTS (SELECT 1 FROM works WHERE id = j.earmark_id AND status = 'final')))
                      RETURNING id" id])
      (delete-files! system id))
    true))

;; Worker

(defn- refuse!
  "Ends the job as failed. extra: {:retry true} for a temporary reason, {:limit \"works\"} for a plan
  limit; without, running it again would give the same result."
  ([message] (refuse! message nil))
  ([message extra] (throw (ex-info message {::refused message ::extra extra}))))

(defn- run-step
  "Calls an engine command. An error the engine reported itself is final; anything else is retried."
  [what f & args]
  (try (apply f args)
       (catch clojure.lang.ExceptionInfo e
         (if-let [error (:error (ex-data e))]
           (refuse! (str what ": " error)
                    {:retry (:retry (ex-data e)) :limit (get-in (ex-data e) [:extra :limit])})
           (throw e)))))

(defn- fail!
  ([system id message] (fail! system id message nil))
  ([{:keys [ds] :as system} id message {:keys [retry limit]}]
   (db/q1 ds ["UPDATE jobs SET status = 'failed', error = ?, retry = ?, plan_limit = ?, finished_at = now() WHERE id = ?"
              message (boolean retry) limit id])
   (delete-files! system id)))

(defn- claim!
  "The oldest waiting job, now 'running', or nil. First deals with jobs that were cut off."
  [{:keys [ds] :as system}]
  (doseq [{:keys [id kind]} (db/q ds ["SELECT id, kind FROM jobs WHERE status = 'running' AND attempts >= ?" max-attempts])]
    (fail! system id (str (if (= "analysis" kind) "The analysis" "Marking") " was interrupted " max-attempts
                          " times. Please try again.")
           {:retry true}))
  (db/q1 ds ["UPDATE jobs SET status = 'queued' WHERE status = 'running'"])
  (db/q1 ds ["UPDATE jobs SET status = 'running', attempts = attempts + 1, registering = false
              WHERE id = (SELECT id FROM jobs WHERE status = 'queued'
                          ORDER BY kind = 'analysis', created_at LIMIT 1 FOR UPDATE SKIP LOCKED)
              RETURNING *"]))

(defn- payload-hex
  [{:keys [ds]} {:keys [kind earmark-id]}]
  (or (:payload-hex
       (db/q1 ds [(if (= "work" kind)
                    "SELECT payload_hex FROM works WHERE id = ?"
                    "SELECT payload_hex FROM purchases WHERE id = ? AND revoked_at IS NULL")
                  earmark-id]))
      (refuse! "This purchase was revoked.")))

(defn- mark!
  "Runs the engine. Returns its embed report plus :peaks."
  [{:keys [embed preview] :as system} job]
  (let [in (input-file system job)
        out (marked-file system job)
        rep (run-step "Could not mark this file" embed in out (payload-hex system job))]
    (when-not (:verified rep)
      (refuse! "The mark could not be read back from the result. Try a longer or louder track."))
    (if (:preview job)
      (if preview
        (merge rep (select-keys (run-step "Could not write the preview" preview out (preview-file system job))
                                [:peaks]))
        (refuse! "This server cannot write previews."))
      rep)))

(defn- analyse!
  "Suggestions for the upload: {:analysis {...} :duration seconds}."
  [{:keys [analyse] :as system} {:keys [id] :as job}]
  (when-not analyse
    (refuse! "Tag suggestions are not set up on this server."))
  (run-step "Could not analyse this file" analyse (input-file system job) (job-dir system id)))

(defn- finalize-work!
  "Registers the marked file. Refuses if the work was registered with another file in the meantime
  (/embed, desktop app); the same file means an earlier attempt of this job got this far."
  [{:keys [ds] :as system} {:keys [account-id earmark-id]} {:keys [fingerprint sha256]}]
  (run-step "Could not register this work" works/finalize! system account-id earmark-id
            {:fingerprint fingerprint :audio-sha256 sha256})
  (when-not (= sha256 (:sha (db/q1 ds ["SELECT audio_sha256 AS sha FROM works WHERE id = ?" earmark-id])))
    (refuse! "This work was registered with another file in the meantime.")))

(defn- finish-analysis!
  "Stores the result with the work and ends the job, unless its owner deleted it while it ran."
  [{:keys [ds]} {:keys [id earmark-id]} {:keys [analysis duration]}]
  (jdbc/with-transaction [tx ds]
    (when (db/q1 tx ["UPDATE jobs SET status = 'done', duration = ?, analysis = ?, finished_at = now()
                      WHERE id = ? RETURNING id" duration (db/jsonb analysis) id])
      (analysis/store! tx earmark-id analysis))))

(defn- finish!
  [{:keys [ds] :as system} {:keys [id kind] :as job} {:keys [duration peaks] :as rep}]
  (if (and (db/q1 ds ["UPDATE jobs SET registering = ? WHERE id = ? RETURNING id" (= "work" kind) id])
           (do (when (= "work" kind) (finalize-work! system job rep))
               (db/q1 ds ["UPDATE jobs SET status = 'done', duration = ?, peaks = ?, finished_at = now()
                           WHERE id = ? RETURNING id"
                          duration (some-> peaks db/jsonb) id])))
    (.delete (input-file system job))
    ;; Deleted by its owner while it ran.
    (delete-files! system id)))

(defn- attempt!
  "Runs f. A refusal fails the job; any other error leaves it 'running', which claim! treats as cut
  off. Returns f's value, :failed or :interrupted."
  [system {:keys [id]} f]
  (try (f)
       (catch InterruptedException e (throw e))
       (catch Throwable e
         (if-let [message (::refused (ex-data e))]
           (do (fail! system id message (::extra (ex-data e))) :failed)
           (do (println "marking job" (str id) "interrupted:" (.getName (class e)))
               :interrupted)))))

(defn run-next!
  "Runs the oldest waiting job, if any. Returns nil (nothing to do), :done, :failed or :interrupted.
  Only the worker may call this."
  [{:keys [ds ^Semaphore embed-lock] :as system}]
  ;; Look before taking the lock: while the queue is empty it belongs to the /embed call.
  (when (db/q1 ds ["SELECT 1 AS x FROM jobs WHERE status IN ('queued', 'running') LIMIT 1"])
    (.acquire embed-lock)
    (let [[job rep] (try (when-let [job (claim! system)]
                           [job (attempt! system job #((if (= "analysis" (:kind job)) analyse! mark!) system job))])
                         (finally (.release embed-lock)))]
      (cond
        (nil? job) nil
        (keyword? rep) rep
        (= "analysis" (:kind job)) (attempt! system job #(do (finish-analysis! system job rep) (delete-files! system (:id job)) :done))
        ;; Without the lock: registering waits for a timestamp server.
        :else (attempt! system job #(do (finish! system job rep) :done))))))

;; Cleaning up

(def ^:private uuid-name #"[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}")

(def ^:private day-ms (* 24 60 60 1000))

(defn sweep!
  "Removes what must not stay: inputs of finished jobs, everything older than 24 h, and what a crash
  left behind. Safe to run next to the worker."
  [{:keys [ds ^File jobs-dir] :as system}]
  (doseq [{:keys [id]} (db/q ds ["UPDATE jobs SET status = 'failed', retry = true, finished_at = now(),
                                    error = 'The queue was too long: not done within 24 hours. Please try again.'
                                  WHERE status = 'queued' AND created_at < now() - interval '24 hours'
                                  RETURNING id"])]
    (delete-files! system id))
  (doseq [{:keys [id]} (db/q ds ["SELECT id FROM jobs
                                  WHERE (status IN ('done', 'failed') AND finished_at < now() - interval '24 hours')
                                     OR (status = 'uploading' AND created_at < now() - interval '6 hours')"])]
    (delete-files! system id)
    (db/q1 ds ["DELETE FROM jobs WHERE id = ?" id]))
  (doseq [{:keys [id status] :as job} (db/q ds ["SELECT id, name, status FROM jobs WHERE status IN ('done', 'failed')"])]
    (if (= "failed" status)
      (delete-files! system id)
      (.delete (input-file system job))))
  ;; Directories without a row (restored database). Only old ones with a job's name: the directory
  ;; may be misconfigured or shared with another server.
  (doseq [^File dir (.listFiles jobs-dir)
          :when (and (re-matches uuid-name (.getName dir))
                     (< (.lastModified dir) (- (System/currentTimeMillis) day-ms))
                     (nil? (db/q1 ds ["SELECT 1 AS x FROM jobs WHERE id = ?" (parse-uuid (.getName dir))])))]
    (uploads/delete-tree dir)))

(defn- drop-cut-off-uploads!
  "At start no upload can be in progress."
  [{:keys [ds] :as system}]
  (doseq [{:keys [id]} (db/q ds ["SELECT id FROM jobs WHERE status = 'uploading'"])]
    (delete-files! system id)
    (db/q1 ds ["DELETE FROM jobs WHERE id = ?" id])))

(defn- work-loop
  [{:keys [^Semaphore jobs-wake] :as system}]
  (while (not (.isInterrupted (Thread/currentThread)))
    (let [result (try (run-next! system)
                      (catch InterruptedException e (throw e))
                      (catch Throwable e
                        (println "marking queue:" (.getName (class e)))
                        :interrupted))]
      (case result
        (:done :failed) nil
        :interrupted (Thread/sleep (* 1000 poll-seconds))
        (do (.tryAcquire jobs-wake poll-seconds TimeUnit/SECONDS)
            (.drainPermits jobs-wake))))))

(defn start!
  "Cleans up, then starts the worker and the periodic sweep. Returns a function that stops both."
  [system]
  (drop-cut-off-uploads! system)
  (let [sweep #(try (sweep! system)
                    (catch Exception e (println "marking queue sweep:" (.getName (class e)))))
        worker (doto (Thread. #(try (work-loop system) (catch InterruptedException _)) "marking-worker")
                 (.setDaemon true)
                 (.start))
        sweeper (Executors/newSingleThreadScheduledExecutor)]
    (.scheduleWithFixedDelay sweeper sweep 0 10 TimeUnit/MINUTES)
    (fn stop! []
      (.shutdownNow sweeper)
      (.interrupt worker)
      (.join worker 10000))))
