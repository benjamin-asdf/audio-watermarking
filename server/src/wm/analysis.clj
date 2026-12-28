(ns wm.analysis
  "Suggestions for a track: tags, BPM and key (API-store.md, \"Analysis\").

  The engine decodes the upload, the tagging service (tagger/, or anything else that speaks its small
  HTTP interface) does the rest. The latest result is stored with the work, private to its owner."
  (:require [clojure.java.io :as io]
            [clojure.string :as str]
            [jsonista.core :as json]
            [wm.db :as db])
  (:import (java.io File)
           (java.net URI)
           (java.net.http HttpClient HttpClient$Version HttpRequest HttpRequest$BodyPublishers
                          HttpResponse$BodyHandlers HttpTimeoutException)
           (java.time Duration)))

(def vocabulary
  "{:genre [...] :mood [...] :instrument [...]}, written by tagger/eval/export_tags.py."
  (json/read-value (io/resource "tags.json") json/keyword-keys-object-mapper))

(def ^:private tag-order [:genre :mood :instrument])

(def ^:private known-tags
  (into {} (map (fn [[category tags]] [(name category) (set tags)])) vocabulary))

(def tagger-deadline-seconds
  "The service needs a few seconds per track; marking waits as long as an analysis runs."
  180)

(defn- unavailable
  [reason]
  (ex-info (str "tagging service: " reason) {:error (str "the tagging service " reason ". Please try again later")
                                              :retry true}))

(def ^:private client
  (delay (-> (HttpClient/newBuilder)
             (.version HttpClient$Version/HTTP_1_1)
             (.connectTimeout (Duration/ofSeconds 5))
             .build)))

(defn ask-tagger
  "POSTs mono 16-bit samples to the service at url and returns its JSON answer. Throws with :error
  when the service is down, too slow or refuses the audio."
  [url ^File pcm sample-rate]
  (let [request (-> (HttpRequest/newBuilder (URI. (str (str/replace url #"/+$" "") "/analyse?rate=" sample-rate)))
                    (.timeout (Duration/ofSeconds tagger-deadline-seconds))
                    (.header "Content-Type" "application/octet-stream")
                    (.POST (HttpRequest$BodyPublishers/ofFile (.toPath pcm)))
                    .build)
        response (try (.send ^HttpClient @client request (HttpResponse$BodyHandlers/ofString))
                      ;; Also covers the connect timeout.
                      (catch HttpTimeoutException _ (throw (unavailable "did not answer in time")))
                      (catch java.io.IOException _ (throw (unavailable "is not reachable"))))
        answer (try (json/read-value ^String (.body response) json/keyword-keys-object-mapper)
                    (catch Exception _ nil))]
    (cond
      (and (= 200 (.statusCode response)) (map? answer)) answer
      (and (= 422 (.statusCode response)) (:error answer)) (throw (ex-info "tagger refused" {:error (:error answer)}))
      :else (throw (unavailable (str "failed (HTTP " (.statusCode response) ")"))))))

(defn- clean
  "Only what the contract allows, whoever answered: known tags, best first within a category."
  [{:keys [bpm key tags]}]
  {:bpm (when (and (number? bpm) (< 20 bpm 400)) (double bpm))
   :key (when (and (string? key) (re-matches #"[A-G][#b]? (major|minor)" key)) key)
   :tags (vec (for [category (map name tag-order)
                    t (sort-by (comp - :score)
                               (filter #(and (= category (:category %)) (number? (:score %))
                                             (contains? (known-tags category) (:tag %)))
                                       tags))]
                {:category category :tag (:tag t) :score (-> (:score t) double (max 0.0) (min 1.0))}))})

(defn analyser
  "Returns (fn [input dir] -> {:analysis {...} :duration seconds-or-nil}). pcm is the engine command
  (fn [input output] report). Throws ex-info with :error for a reason the owner should read."
  [pcm tagger-url]
  (fn [input dir]
    (let [samples (io/file dir "samples.pcm")]
      (try
        (let [{:keys [sample-rate duration truncated]} (pcm input samples)]
          {:analysis (clean (ask-tagger tagger-url samples sample-rate))
           :duration (when-not truncated duration)})
        (finally (.delete samples))))))

(defn store!
  "Keeps the latest result per work."
  [ds work-id analysis]
  (db/q1 ds ["INSERT INTO work_analyses (work_id, analysis) VALUES (?, ?)
              ON CONFLICT (work_id) DO UPDATE SET analysis = excluded.analysis, created_at = now()"
             work-id (db/jsonb analysis)]))

(defn own-analysis
  [{:keys [ds]} account-id work-id]
  (:analysis (db/q1 ds ["SELECT a.analysis FROM work_analyses a JOIN works w ON w.id = a.work_id
                         WHERE a.work_id = ? AND w.account_id = ?" work-id account-id])))
