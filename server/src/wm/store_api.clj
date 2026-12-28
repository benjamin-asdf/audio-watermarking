(ns wm.store-api
  "HTTP routes for purchase IDs and the marking queue (API-store.md, \"Marking jobs\", \"Purchases\",
  \"Analysis\")."
  (:require [wm.analysis :as analysis]
            [wm.jobs :as jobs]
            [wm.purchases :as purchases]))

(def ^:private Id [:re #"^\d{1,20}$"])

(def ^:private errors
  {:not-found [404 "not found"]
   :work-pending [409 "This work is not registered yet: mark it first."]
   :unknown-licence [400 "unknown licence"]
   :other-licence [409 "This buyer already has a purchase of this work with another licence."]
   :already-final [409 "This work is already marked and registered. Create a new work for another file."]
   :revoked [409 "This purchase was revoked."]
   :job-open [409 "A job of this kind for this ID is already waiting or running."]
   :too-many-jobs [429 (str "At most " jobs/max-held-per-account " jobs at a time. "
                            "Fetch and delete finished ones, or try again later.")]
   :disk-full [503 "The server is out of space for uploads right now. Try again later."]
   :empty [400 "The upload is empty. Send the audio as the raw request body."]
   :too-large [413 "file too large"]
   :too-slow [408 "The upload was too slow. Try again with a faster connection."]})

(defn- error-response
  [error]
  (let [[status message] (errors error)]
    {:status status :body {:error message}}))

(defn- path-param [r k] (get-in r [:parameters :path k]))

(defn- submit
  [system kind]
  (fn [{:keys [account-id body] :as r}]
    (let [{:keys [name format preview]} (get-in r [:parameters :query])
          {:keys [job error]} (jobs/submit! system account-id
                                            {:kind kind
                                             :earmark-id (parse-long (path-param r :id))
                                             :name name
                                             :format (or format "flac")
                                             :preview (boolean preview)}
                                            body)]
      (if error (error-response error) {:status 202 :body job}))))

(defn- submit-query
  [& extra]
  (into [:map
         [:name {:optional true} [:string {:max 200}]]
         [:format {:optional true} [:enum "flac" "wav"]]]
        extra))

(defn routes
  "authed: route data that requires a login and puts :account-id on the request."
  [system authed]
  [["/works/:id/jobs"
    (merge authed {:parameters {:path [:map [:id Id]]
                                :query (submit-query [:preview {:optional true} :boolean])}
                   :post {:handler (submit system "work")}})]
   ["/tags" {:get {:handler (fn [_] {:status 200 :body {:tags analysis/vocabulary}})}}]
   ["/works/:id/analysis"
    (merge authed {:parameters {:path [:map [:id Id]]}
                   :get {:handler (fn [r]
                                    (if-let [a (analysis/own-analysis system (:account-id r) (parse-long (path-param r :id)))]
                                      {:status 200 :body a}
                                      (error-response :not-found)))}
                   :post {:parameters {:query [:map [:name {:optional true} [:string {:max 200}]]]}
                          :handler (submit system "analysis")}})]
   ["/works/:id/purchases"
    (merge authed {:parameters {:path [:map [:id Id]]}
                   :post {:parameters {:body purchases/NewPurchase}
                          :handler (fn [r]
                                     (let [{:keys [created existing error]}
                                           (purchases/create! system (:account-id r) (parse-long (path-param r :id))
                                                              (get-in r [:parameters :body]))]
                                       (cond error (error-response error)
                                             created {:status 201 :body created}
                                             :else {:status 200 :body existing})))}})]
   ["/me/purchases"
    (merge authed {:get {:parameters {:query [:map [:work-id {:optional true} Id]]}
                         :handler (fn [r]
                                    (let [wanted (get-in r [:parameters :query :work-id])
                                          work-id (some-> wanted parse-long)]
                                      {:status 200
                                       ;; 20 digits may exceed a long: no such work, not "all works".
                                       :body {:purchases (if (and wanted (nil? work-id))
                                                           []
                                                           (purchases/list-own system (:account-id r) work-id))}}))}})]
   ["/purchases/:id/revoke"
    (merge authed {:parameters {:path [:map [:id Id]]}
                   :post {:handler (fn [r]
                                     (if-let [p (purchases/revoke! system (:account-id r) (parse-long (path-param r :id)))]
                                       {:status 200 :body p}
                                       (error-response :not-found)))}})]
   ["/purchases/:id/jobs"
    (merge authed {:parameters {:path [:map [:id Id]] :query (submit-query)}
                   :post {:handler (submit system "purchase")}})]
   ["/jobs/:id"
    (merge authed {:parameters {:path [:map [:id :uuid]]}
                   :get {:handler (fn [r]
                                    (if-let [job (jobs/own-view system (:account-id r) (path-param r :id))]
                                      {:status 200 :body job}
                                      (error-response :not-found)))}
                   :delete {:handler (fn [r]
                                       (if (jobs/delete! system (:account-id r) (path-param r :id))
                                         {:status 204}
                                         (error-response :not-found)))}})]
   ["/jobs/:id/files/:which"
    (merge authed {:parameters {:path [:map [:id :uuid] [:which [:enum "marked" "preview"]]]}
                   :get {:handler (fn [r]
                                    (if-let [{:keys [file content-type filename]}
                                             (jobs/result-file system (:account-id r) (path-param r :id)
                                                               (path-param r :which))]
                                      {:status 200
                                       :headers {"Content-Type" content-type
                                                 "Content-Disposition" (str "attachment; filename=\"" filename "\"")}
                                       :body file}
                                      (error-response :not-found)))}})]])
