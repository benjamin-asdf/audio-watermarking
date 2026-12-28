(ns wm.main
  (:require [clojure.java.io :as io]
            [clojure.string :as str]
            [jsonista.core :as json]
            [ring.adapter.jetty :as jetty]
            [wm.analysis :as analysis]
            [wm.api :as api]
            [wm.auth :as auth]
            [wm.db :as db]
            [wm.jobs :as jobs]
            [wm.mail :as mail]
            [wm.ots :as ots]
            [wm.tsa :as tsa]
            [wm.works :as works])
  (:import (java.lang ProcessBuilder$Redirect)
           (java.nio.file Files)
           (java.nio.file.attribute PosixFilePermissions)
           (java.util List)
           (java.util.concurrent Executors Semaphore TimeUnit)))

(defn- env [k default] (or (System/getenv k) default))

(def default-data-dir (str (System/getProperty "user.home") "/.local/share/audio-watermarking"))

(defn load-secret
  "HMAC secret for payload tags. Created (chmod 600) on first start if missing. Never logged."
  ^bytes [path]
  (let [f (io/file path)]
    (when-not (.exists f)
      (io/make-parents f)
      (.createNewFile f)
      ;; Restrict before writing, so the secret is never world-readable.
      (Files/setPosixFilePermissions (.toPath f) (PosixFilePermissions/fromString "rw-------"))
      (spit f (auth/random-token)))
    (.getBytes (str/trim (slurp f)) "UTF-8")))

(def engine-deadline-minutes 30)

(def ^:private engine-turn
  "One engine process at a time, whoever needs it: each may take up to 1.5 GB, and the box has no room
  for two. Fair, so that a lookup waits for one track, not for the whole queue."
  (Semaphore. 1 true))

(defn- run-wmark*
  "Runs one engine command and returns its JSON report; throws with :error if the engine reports one.
  The deadline keeps a file that hangs the engine from blocking all marking."
  [wmark-cmd & args]
  (let [p (-> (ProcessBuilder. ^List (mapv str (cons wmark-cmd args)))
              (.redirectError ProcessBuilder$Redirect/DISCARD)
              .start)
        out (future (slurp (.getInputStream p)))]
    (try
      (when-not (.waitFor p engine-deadline-minutes TimeUnit/MINUTES)
        (throw (ex-info "wmark timed out" {:error "it took too long"})))
      (let [r (json/read-value ^String @out json/keyword-keys-object-mapper)]
        (when-not (zero? (.exitValue p))
          (throw (ex-info (str "wmark " (first args) " failed") {:error (:error r)})))
        r)
      (finally (.destroyForcibly p)))))

(defn- run-wmark
  [wmark-cmd & args]
  (.acquire ^Semaphore engine-turn)
  (try (apply run-wmark* wmark-cmd args)
       (finally (.release ^Semaphore engine-turn))))

(defn wmark-detect
  "Runs the engine CLI on a file. Returns {:candidates [hex ...] :fingerprint [int ...]}."
  [wmark-cmd file]
  (let [r (run-wmark wmark-cmd "detect" file)]
    {:candidates (mapv :payload (:candidates r))
     :fingerprint (:fingerprint r)}))

(defn wmark-embed
  "Marks input into output (lossless, by extension). Returns {:verified :fingerprint :sha256 :duration}."
  [wmark-cmd input output payload-hex]
  (select-keys (run-wmark wmark-cmd "embed" input output payload-hex)
               [:verified :fingerprint :sha256 :duration]))

(defn wmark-preview
  "Writes a compressed preview (.mp3) of a marked file. Returns {:duration :peaks}."
  [wmark-cmd input output]
  (try
    (select-keys (run-wmark wmark-cmd "preview" input output) [:duration :peaks])
    (catch clojure.lang.ExceptionInfo e
      ;; An engine from before the preview command answers with its usage line.
      (if (some-> (:error (ex-data e)) (str/starts-with? "usage:"))
        (throw (ex-info "wmark has no preview command"
                        {:error "the installed wmark has no preview command, it needs an update"}))
        (throw e)))))

(defn wmark-pcm
  "Decodes input into plain samples for the tagging service. Returns {:sample-rate :duration :truncated}."
  [wmark-cmd input output]
  (let [{:keys [sample_rate duration truncated]} (run-wmark wmark-cmd "pcm" input output)]
    {:sample-rate sample_rate :duration duration :truncated truncated}))

(defn log-login-link
  "Dev mail transport: prints the magic link instead of sending it."
  [{:keys [email link]}]
  (println "LOGIN LINK for" email ":" link))

(defn login-transport
  "SMTP when WM_SMTP_HOST is set, else the log. Addresses under .invalid (RFC 2606, never
  deliverable) always go to the log: the smoke test reads its link from there."
  []
  (if-let [host (env "WM_SMTP_HOST" nil)]
    (let [cfg {:host host
               :port (parse-long (env "WM_SMTP_PORT" "587"))
               :user (env "WM_SMTP_USER" nil)
               :password (env "WM_SMTP_PASSWORD" nil)
               :from (env "WM_MAIL_FROM" nil)}]
      (fn [{:keys [email] :as login}]
        (if (str/ends-with? email ".invalid")
          (log-login-link login)
          (do (mail/send-login cfg login)
              (println "login mail sent to" email)))))
    log-login-link))

(defn system
  []
  (let [ds (db/datasource (env "WM_DB_URL" "jdbc:postgresql://localhost:5439/wm?user=wm"))
        pool (Executors/newFixedThreadPool 2)]
    {:ds ds
     :pool pool
     :secret (load-secret (env "WM_SECRET_FILE" (str default-data-dir "/payload-secret")))
     :engine (keyword (env "WM_ENGINE" "earmark"))
     ;; Plan limits (wm.plans) are refused only with this on.
     :enforce-plans (= "true" (env "WM_ENFORCE_PLANS" "false"))
     :public-url (env "WM_PUBLIC_URL" "http://localhost:8090")
     ;; Mount prefix behind a shared reverse proxy, e.g. "/earmark"; WM_PUBLIC_URL includes it.
     :base-path (str/replace (env "WM_BASE_PATH" "") #"/$" "")
     ;; Extra CORS origins, comma separated. Dev: http://localhost:1430 for `cargo tauri dev`.
     :cors-origins (remove str/blank? (str/split (env "WM_CORS_ORIGINS" "") #"\s*,\s*"))
     :send-login (login-transport)
     :stamp ots/stamp
     ;; RFC 3161 TSAs, tried in order. Comma separated override: WM_TSA_URLS.
     :tsa-stamp (partial tsa/stamp (if-let [u (env "WM_TSA_URLS" nil)]
                                     (str/split u #"\s*,\s*")
                                     tsa/default-urls))
     :upgrade ots/upgrade
     :stamp-async (fn [f] (.submit pool ^Runnable f))
     :detect (partial wmark-detect (env "WM_WMARK_CMD" "wmark"))
     :embed (partial wmark-embed (env "WM_WMARK_CMD" "wmark"))
     :preview (partial wmark-preview (env "WM_WMARK_CMD" "wmark"))
     ;; Tag suggestions need the service in tagger/ (WM_TAGGER_URL, e.g. http://127.0.0.1:8107);
     ;; without it analysis jobs fail and everything else works.
     :analyse (when-let [url (not-empty (env "WM_TAGGER_URL" ""))]
                (analysis/analyser (partial wmark-pcm (env "WM_WMARK_CMD" "wmark")) url))
     ;; One marking at a time, queued or direct: the box is small.
     :embed-lock (Semaphore. 1)}))

(defn -main
  [& _]
  (let [{:keys [ds] :as sys} (merge (system) (jobs/make-queue (env "WM_JOBS_DIR" (str default-data-dir "/jobs"))))
        port (parse-long (env "WM_PORT" "8090"))]
    (db/migrate! ds)
    (doto (Executors/newSingleThreadScheduledExecutor)
      (.scheduleWithFixedDelay #(do (try (works/upgrade-pending-proofs! sys)
                                         (catch Exception e (println "ots upgrade job:" (ex-message e))))
                                    (try (works/stamp-missing-tsa! sys)
                                         (catch Exception e (println "tsa backfill job:" (ex-message e)))))
                               1 30 TimeUnit/MINUTES))
    (jobs/start! sys)
    ;; Jetty hands request bodies over as streams: uploads go to disk (wm.uploads) and never lie in the
    ;; heap. A connection on which nothing moves is closed after the idle time, which also ends stalled uploads.
    (jetty/run-jetty (api/handler sys) {:host (env "WM_BIND" "127.0.0.1") :port port :join? false
                                        :max-threads 200 :max-idle-time 60000 :send-server-version? false})
    (println "listening on" port)))
