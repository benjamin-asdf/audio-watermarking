(ns wm.analysis-test
  "Analysis jobs with a fake engine and a fake tagging service that speaks real HTTP."
  (:require [clojure.java.io :as io]
            [clojure.string :as str]
            [clojure.test :refer [deftest is testing use-fixtures]]
            [jsonista.core :as json]
            [org.httpkit.server :as http]
            [wm.analysis :as analysis]
            [wm.api :as api]
            [wm.api-test :as t]
            [wm.jobs :as jobs]
            [wm.jobs-test :as jt]
            [wm.purchases-test :as pt]))

(use-fixtures :each t/reset-db jt/with-queue)

(def ^:private genre (first (:genre analysis/vocabulary)))
(def ^:private mood (first (:mood analysis/vocabulary)))

(defn- fake-pcm [in out]
  (spit out (str "PCM " (slurp in)))
  {:sample-rate 44100 :duration 12.5 :truncated false})

(defn- with-tagger
  "Calls (f url requests) while an HTTP server answers every request with (answer request)."
  [answer f]
  (let [requests (atom [])
        server (http/run-server (fn [r]
                                  (swap! requests conj (-> (select-keys r [:uri :query-string])
                                                           (assoc :body (some-> (:body r) slurp))))
                                  (answer r))
                                {:ip "127.0.0.1" :port 0 :legacy-return-value? false})]
    (try (f (str "http://127.0.0.1:" (http/server-port server)) requests)
         (finally (http/server-stop! server)))))

(defn- answering [status body]
  (constantly {:status status :headers {"Content-Type" "application/json"} :body (json/write-value-as-string body)}))

(defn- system-with [url] (assoc t/system :analyse (analysis/analyser fake-pcm url)))

(defn- submit! [work-id session]
  (jt/submit! (str "/api/works/" work-id "/analysis?name=My%20Song.wav") session))

(defn- job-id [response] (get-in response [:json :id]))

(deftest analysis-job
  (let [session (t/login! "a@example.org")
        {:keys [work-id]} (jt/new-work! session)
        uri (str "/api/works/" work-id "/analysis")
        expected {:bpm 100.0 :key "D minor"
                  :tags [{:category "genre" :tag genre :score 0.81} {:category "mood" :tag mood :score 1.0}]}]
    (is (= 404 (:status (t/call :get uri nil session))) "none yet")
    (with-tagger
      (answering 200 {:bpm 100 :key "D minor" :extra "ignored"
                      :tags [{:category "mood" :tag mood :score 1.5} {:category "genre" :tag "no such tag" :score 0.9}
                             {:category "genre" :tag genre :score 0.81} {:category "colour" :tag "red" :score 1}]})
      (fn [url requests]
        (let [r (submit! work-id session)
              id (job-id r)]
          (is (= 202 (:status r)))
          (is (= {:id id :status "queued" :error nil :files [] :duration nil :peaks nil} (:json r)))
          (is (= 409 (:status (submit! work-id session))) "one open analysis per work")
          (is (= :done (jobs/run-next! (system-with url))))
          (is (= {:id id :status "done" :error nil :files [] :duration 12.5 :peaks nil :analysis expected}
                 (jt/job id session))
              "unknown tags are dropped, scores stay within 0 to 1, best first by category")
          (is (= [{:uri "/analyse" :query-string "rate=44100" :body "PCM audio"}] @requests))
          (is (= #{} (jt/files-on-disk)))
          (is (= 404 (:status (t/call :get (str "/api/jobs/" id "/files/marked") nil session))))
          (is (= 204 (:status (t/call :delete (str "/api/jobs/" id) nil session)))))))
    (testing "stored with the work, for its owner only, and the work itself is unchanged"
      (is (= expected (:json (t/call :get uri nil session))))
      (let [other (t/login! "b@example.org")]
        (is (= [404 404 401] [(:status (t/call :get uri nil other)) (:status (submit! work-id other)) (:status (t/call :get uri))])))
      (is (= 404 (:status (t/call :get (str "/api/works/" work-id)))) "still pending"))
    (testing "a new analysis replaces it"
      (with-tagger (answering 200 {:bpm nil :key nil :tags []})
        (fn [url _]
          (submit! work-id session)
          (is (= :done (jobs/run-next! (system-with url))))
          (is (= {:bpm nil :key nil :tags []} (:json (t/call :get uri nil session)))))))))

(deftest final-works-and-the-public-record
  (let [session (t/login! "a@example.org")
        work-id (pt/final-work! session)
        public #(:json (t/call :get (str "/api/works/" work-id)))
        before (public)]
    (with-tagger (answering 200 {:bpm 100 :key "D minor" :tags []})
      (fn [url _]
        (is (= 202 (:status (submit! work-id session))))
        (is (= :done (jobs/run-next! (system-with url))))))
    (is (= before (public)))))

(deftest failures-are-clear-and-leave-marking-alone
  (let [session (t/login! "a@example.org")
        fails (fn [system]
                (let [work-id (:work-id (jt/new-work! session))
                      id (job-id (submit! work-id session))]
                  (is (= :failed (jobs/run-next! system)))
                  (is (= #{} (jt/files-on-disk)))
                  (is (= 404 (:status (t/call :get (str "/api/works/" work-id "/analysis") nil session))))
                  (let [{:keys [status error] :as job} (jt/job id session)]
                    (is (= "failed" status))
                    (is (not (contains? job :analysis)))
                    error)))]
    (is (= "Tag suggestions are not set up on this server." (fails t/system)))
    (is (str/includes? (fails (system-with "http://127.0.0.1:1")) "the tagging service is not reachable"))
    (with-tagger (answering 500 {:error "internal error"})
      (fn [url _] (is (str/includes? (fails (system-with url)) "failed (HTTP 500)"))))
    (with-tagger (constantly {:status 200 :body "<html>"})
      (fn [url _] (is (str/includes? (fails (system-with url)) "the tagging service failed"))))
    (with-tagger (answering 422 {:error "the track is shorter than a second"})
      (fn [url _] (is (= "Could not analyse this file: the track is shorter than a second" (fails (system-with url))))))
    (with-redefs [analysis/tagger-deadline-seconds 1]
      (with-tagger (fn [_] (Thread/sleep 1500) {:status 200 :body "{}"})
        (fn [url _] (is (str/includes? (fails (system-with url)) "did not answer in time")))))
    (is (str/includes? (fails (assoc t/system :analyse (analysis/analyser
                                                        (fn [& _] (throw (ex-info "x" {:error "unsupported format"})))
                                                        "http://127.0.0.1:1")))
                       "Could not analyse this file: unsupported format"))
    (testing "marking works while the service is down"
      (let [id (jt/work-job! session)]
        (is (= :done (jobs/run-next! (system-with "http://127.0.0.1:1"))))
        (is (= "done" (:status (jt/job id session))))))))

(deftest next-to-marking
  (let [session (t/login! "a@example.org")
        {:keys [work-id]} (jt/new-work! session)
        analysis-id (job-id (submit! work-id session))
        marking-id (get-in (jt/submit! (str "/api/works/" work-id "/jobs") session) [:json :id])]
    (is (string? marking-id) "both kinds may be open for one work")
    (with-tagger (answering 200 {:bpm nil :key nil :tags []})
      (fn [url _]
        (is (= :done (jobs/run-next! (system-with url))))
        (is (= ["queued" "done"] (map #(:status (jt/job % session)) [analysis-id marking-id])) "marking goes first")
        (is (= :done (jobs/run-next! (system-with url))))
        (is (= "done" (:status (jt/job analysis-id session))))
        (testing "finished analyses do not count towards the limit, waiting ones do"
          (dotimes [_ (dec jobs/max-held-per-account)] (is (string? (jt/work-job! session))))
          (is (= 429 (:status (submit! (:work-id (jt/new-work! session)) session)))))))))

(deftest deleted-while-analysed
  (let [session (t/login! "a@example.org")
        {:keys [work-id]} (jt/new-work! session)
        id (job-id (submit! work-id session))]
    (with-tagger (fn [_]
                   (t/call :delete (str "/api/jobs/" id) nil session)
                   ((answering 200 {:bpm 90 :key nil :tags []}) nil))
      (fn [url _] (jobs/run-next! (system-with url))))
    (is (= #{} (jt/files-on-disk)))
    (is (= 404 (:status (t/call :get (str "/api/works/" work-id "/analysis") nil session))))))

(deftest vocabulary-is-public
  (let [{:keys [status json]} (t/call :get "/api/tags")]
    (is (= 200 status))
    (is (= {:tags analysis/vocabulary} json))
    (is (= #{:genre :mood :instrument} (set (keys (:tags json)))))
    (is (every? #(and (seq %) (apply distinct? %)) (vals (:tags json))))))
