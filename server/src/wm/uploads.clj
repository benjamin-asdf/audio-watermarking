(ns wm.uploads
  "Helpers for uploaded audio, shared by the direct marking call and the marking queue."
  (:require [clojure.string :as str])
  (:import (java.io File)))

(def max-bytes (* 300 1024 1024))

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
