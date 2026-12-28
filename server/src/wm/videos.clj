(ns wm.videos
  "Which earmark IDs were found in which YouTube videos. The server never contacts YouTube: the
  desktop app reads the audio on the user's machine and reports what it found."
  (:require [clojure.string :as str]
            [next.jdbc :as jdbc]
            [wm.db :as db]
            [wm.payload :as payload]
            [wm.refusal :refer [refuse!]]
            [wm.works :as works])
  (:import (java.util.concurrent Semaphore TimeUnit)))

(def Url [:string {:max 10000}])

(def ^:private max-matches
  "Tracks shown per video and taken from one report. Reports are claims by anybody with an account:
  without a limit they could make /resolve expensive. The reporting accounts take turns, so that one
  of them cannot crowd out the others."
  20)

(def ^:private comparisons
  "Comparing fingerprints is slow for long ones; one report at a time leaves a core for the rest."
  (Semaphore. 1))

(def ^:private youtube-hosts
  #{"youtube.com" "www.youtube.com" "m.youtube.com" "music.youtube.com"
    "youtube-nocookie.com" "www.youtube-nocookie.com"})

(def ^:private not-videos
  "Path segments of /embed/ that look like a video ID but are not one."
  #{"videoseries" "live_stream"})

(defn video-id
  "The 11-character video ID of a YouTube link (watch, youtu.be, shorts, embed, live), or nil.
  The scheme may be missing, as in links copied by hand."
  [url]
  (when-let [[_ authority path query]
             (re-matches #"(?:(?i:https?)://)?([^/?#\s]+)(/[^?#]*)?(?:\?([^#]*))?(?:#.*)?" (str/trim url))]
    (let [host (str/replace (str/lower-case authority) #":\d+$" "")
          [a b] (remove str/blank? (str/split (or path "") #"/"))
          id (cond
               (#{"youtu.be" "www.youtu.be"} host) a
               (not (youtube-hosts host)) nil
               (= "watch" a) (some->> (str/split (or query "") #"&")
                                      (some #(when (str/starts-with? % "v=") (subs % 2))))
               (#{"shorts" "embed" "live"} a) b)]
      (when (and id (re-matches #"[A-Za-z0-9_-]{11}" id) (not (not-videos id)))
        id))))

(defn- detected-ids
  "Distinct IDs among the candidates that we issued (their tag checks out)."
  [{:keys [secret engine]} candidates]
  (let [layout (payload/layouts engine)]
    (->> candidates
         (keep #(let [{:keys [valid? work-id]} (payload/decode layout secret %)]
                  (when valid? work-id)))
         distinct)))

(defn- lookup-id
  "works/lookup for one ID. Returns nil unless it belongs to a registered work."
  [{:keys [secret engine] :as system} earmark-id fingerprint]
  (let [found (works/lookup system [(payload/encode (payload/layouts engine) secret earmark-id)] fingerprint)]
    (when (:work found) found)))

(defn- match
  [system {:keys [earmark-id audio]}]
  (when-let [{:keys [work purchase]} (lookup-id system earmark-id nil)]
    {:earmark-id (str (or (:id purchase) (:work-id work)))
     :work-id (:work-id work)
     :artist (get-in work [:record :artist])
     :title (get-in work [:record :title])
     :audio audio
     :reported-by "desktop-app"
     :revoked (boolean (:revoked purchase))
     :licence (:licence (or purchase work))
     :licences (:licences work)}))

(defn- video-entry
  "Everything of an Entry that depends on the video only."
  [{:keys [ds] :as system} id]
  (let [checked (db/q1 ds ["SELECT checked_at FROM checked_videos WHERE video_id = ?" id])
        matches (into [] (keep #(match system %))
                      (db/q ds ["SELECT earmark_id, audio FROM
                                   (SELECT *, row_number() OVER (PARTITION BY reported_by
                                      ORDER BY audio = 'verified' DESC, reported_at, earmark_id) AS turn
                                    FROM video_matches WHERE video_id = ?) m
                                 ORDER BY turn, audio = 'verified' DESC, reported_at, earmark_id LIMIT ?" id max-matches]))]
    {:video-id id
     :status (cond (seq matches) "detected" checked "no-mark" :else "unknown")
     :checked-at (db/iso-time (:checked-at checked))
     :matches matches}))

(defn resolve-urls
  "One Entry per link, in input order, from stored reports only."
  [system urls]
  ;; One connection for everything: the datasource opens a new one per query.
  (with-open [conn (jdbc/get-connection (:ds system))]
    (let [entry (memoize #(video-entry (assoc system :ds conn) %))]
      (mapv (fn [url]
              (assoc (if-let [id (video-id url)]
                       (entry id)
                       {:video-id nil :status "invalid-url" :checked-at nil :matches []})
                     :url url))
            urls))))

(defn- found-matches
  "[[earmark-id audio] ...] for the registered works among the candidates."
  [system candidates fingerprint]
  (when-let [ids (seq (take max-matches (detected-ids system candidates)))]
    (when-not (.tryAcquire ^Semaphore comparisons 60 TimeUnit/SECONDS)
      (refuse! 503 "Too many videos are being checked right now. Try again in a few minutes."))
    (try
      (doall (for [earmark-id ids
                   :let [found (lookup-id system earmark-id fingerprint)]
                   :when found]
               [earmark-id (name (:status found))]))
      (finally (.release ^Semaphore comparisons)))))

(defn- store-report!
  "matches: [[earmark-id audio] ...]. A report without a match never removes or re-dates a stored
  one, and a weaker audio status never replaces a stronger one."
  [ds account-id id matches]
  (jdbc/with-transaction [tx ds]
    (db/q1 tx ["INSERT INTO checked_videos (video_id) VALUES (?)
                ON CONFLICT (video_id) DO UPDATE SET checked_at = now()
                WHERE ? OR NOT EXISTS (SELECT 1 FROM video_matches m WHERE m.video_id = checked_videos.video_id)"
               id (boolean (seq matches))])
    (doseq [[earmark-id audio] (sort-by first matches)]
      (db/q1 tx ["INSERT INTO video_matches AS m (video_id, earmark_id, audio, reported_by)
                  VALUES (?, ?, ?, ?)
                  ON CONFLICT (video_id, earmark_id) DO UPDATE
                    SET audio = EXCLUDED.audio, reported_by = EXCLUDED.reported_by, reported_at = now()
                    WHERE array_position(ARRAY['id-found', 'audio-differs', 'verified'], EXCLUDED.audio)
                        > array_position(ARRAY['id-found', 'audio-differs', 'verified'], m.audio)"
                 id earmark-id audio account-id]))))

(defn report!
  "Stores what the desktop app read from a video and returns the video's Entry; nil when the link is
  not a YouTube video. Only IDs of registered works are stored."
  [{:keys [ds] :as system} account-id {:keys [url candidates fingerprint]}]
  (when-let [id (video-id url)]
    (store-report! ds account-id id (found-matches system candidates fingerprint))
    (first (resolve-urls system [url]))))
