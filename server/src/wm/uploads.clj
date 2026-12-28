(ns wm.uploads
  "Helpers for uploaded audio, shared by reading, the direct marking call and the marking queue."
  (:require [clojure.string :as str])
  (:import (java.io File FileOutputStream InputStream)))

(def max-bytes (* 300 1024 1024))

(def min-free-bytes
  "Uploads are refused below this much free disk space, whoever asks."
  (* 3 1024 1024 1024))

(def ^:private buffer-bytes (* 64 1024))

(def min-bytes-per-second
  "Slower uploads are ended after a minute: they would hold a place on the server for hours."
  (* 25 1024))

(defn- too-slow?
  [size started]
  (let [seconds (/ (- (System/nanoTime) started) 1e9)]
    (and (< 60 seconds) (< size (* seconds min-bytes-per-second)))))

(defn receive!
  "Writes a request body to file, through a small buffer. Returns nil, or why the upload is refused:
  :empty | :too-large | :disk-full | :too-slow. The caller removes the file, also when the client goes away and
  this throws."
  [^InputStream body ^File file]
  (if (nil? body)
    :empty
    (let [buffer (byte-array buffer-bytes)
          started (System/nanoTime)]
      (with-open [in body
                  out (FileOutputStream. file)]
        (loop [size 0 chunk 0]
          (let [n (.read in buffer)]
            (cond
              (neg? n) (when (zero? size) :empty)
              (< max-bytes (+ size n)) :too-large
              (too-slow? (+ size n) started) :too-slow
              ;; Every 16 MB: other uploads fill the disk at the same time.
              (and (zero? (mod chunk 256)) (< (.getUsableSpace (.getParentFile file)) min-free-bytes)) :disk-full
              :else (do (.write out buffer 0 n)
                        (recur (+ size n) (inc chunk))))))))))

(defn delete-tree
  [^File dir]
  (doseq [f (reverse (file-seq dir))] (.delete ^File f)))

(defn safe-ext
  [name]
  (or (some->> name (re-find #"\.([A-Za-z0-9]{1,5})$") second str/lower-case) "audio"))

(defn download-name
  "Name for a result: the upload's name with its extension replaced by suffix (\"marked.flac\")."
  [name suffix]
  (str (or (some-> name (str/replace #"\.[A-Za-z0-9]{1,5}$" "") (str/replace #"[^\w .()-]" "_") not-empty)
           "track")
       "." suffix))
