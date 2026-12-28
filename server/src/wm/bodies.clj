(ns wm.bodies
  "Request bodies arrive as streams. Audio goes to disk (wm.uploads). Everything the router's
  middleware parses (JSON and muuntaja's other formats) ends up in the heap, so its size is limited."
  (:import (java.io FilterInputStream InputStream IOException)))

(def small-bytes
  "Enough for the largest lookup: 100000 fingerprint values."
  (* 2 1024 1024))

(def large-bytes
  "For signed-in clients: a licence document of 5 MB in base64 or with escapes."
  (* 12 1024 1024))

(defn- limited-stream
  "Fails after (allowed? size) turns false."
  [^InputStream in allowed?]
  (let [size (volatile! 0)
        count! (fn [n]
                 (when (pos? n) (vswap! size + n))
                 (when-not (allowed? @size) (throw (IOException. "request body too large")))
                 n)]
    (proxy [FilterInputStream] [in]
      (read
        ([] (let [b (.read in)] (when-not (neg? b) (count! 1)) b))
        ([buffer] (count! (.read in ^bytes buffer)))
        ([buffer off len] (count! (.read in ^bytes buffer (int off) (int len))))))))

(defn wrap-limits
  "A body that is not of a parsed type loses its content type: nothing but the upload routes looks at
  it then, whatever the client calls it (curl's default type is a form, which ring would read whole)."
  [handler signed-in?]
  (fn [{:keys [headers ^InputStream body] :as request}]
    (if-not (re-find #"(?i)json|edn|transit|msgpack" (get headers "content-type" ""))
      (handler (-> request (update :headers dissoc "content-type") (dissoc :content-type)))
      (let [length (some-> (get headers "content-length") parse-long)
            large? (delay (some? (signed-in? request)))
            allowed? (fn [size] (or (<= size small-bytes) (and (<= size large-bytes) @large?)))]
        (if (and length (not (allowed? length)))
          {:status 413
           :headers {"Content-Type" "application/json; charset=utf-8"}
           :body "{\"error\":\"The request is too large.\"}"}
          (handler (cond-> request body (assoc :body (limited-stream body allowed?)))))))))
