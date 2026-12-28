(ns wm.refusal
  "Errors the caller is told about, thrown from anywhere below a route (also inside a transaction,
  which they roll back). wm.api turns them into the answer.")

(defn refuse!
  "extra: more keys for the answer's body."
  ([status error] (refuse! status error nil))
  ([status error extra]
   (throw (ex-info error {:type ::refused :status status :error error :extra extra}))))

(defn response
  [e]
  (let [{:keys [status error extra]} (ex-data e)]
    {:status status :body (merge extra {:error error})}))
