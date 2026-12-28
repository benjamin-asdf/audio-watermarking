(ns wm.ui.request
  "Shared handling of API answers for the account pages.")

(defn- message
  [{:keys [status body]}]
  (cond (= 401 status) "Please sign in again."
        (string? (:error body)) (:error body)
        (= 413 status) "The file is too large."
        (= 400 status) "The server did not accept these entries. Please check the fields."
        :else (str "Server error " status ". Please try again.")))

(defn checked
  "Promise of the response body; rejects with an ex-info ({:status}) unless the status is 2xx."
  [response]
  (.then response
         (fn [{:keys [status body] :as resp}]
           (if (<= 200 status 299)
             body
             (throw (ex-info (message resp) {:status status}))))))

(defn error-text
  "User-facing text of a rejected promise. Network failures arrive as a TypeError from fetch."
  [e]
  (if (instance? cljs.core/ExceptionInfo e)
    (ex-message e)
    "Could not reach the server. Please try again."))

(defn signed-out?
  [e]
  (= 401 (:status (ex-data e))))

(defn error-banner
  [text]
  (when text [:div.banner.warn {:role "alert"} text]))

(defn focus-ref
  "Ref callback: moves the focus to an element when it appears (new view, confirmation)."
  [^js el]
  (when el (.focus el)))
