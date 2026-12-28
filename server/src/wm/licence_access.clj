(ns wm.licence-access
  "The only place where purchases touch licences.
  STAND-IN until the licence registry (branch store-core) is merged: it knows the four presets in
  version 1 and no custom licences. At the merge, replace the body of `licence` and delete
  `placeholder-presets`; nothing else in purchases, jobs or lookup depends on it.")

(def ^:private placeholder-presets
  {"free-credit" {:name "Free with credit" :credit true :exclusive false}
   "creator" {:name "Creator" :credit true :exclusive false}
   "commercial" {:name "Commercial" :credit false :exclusive false}
   "exclusive" {:name "Exclusive" :credit false :exclusive true}})

(defn licence
  "The full public Licence (API-store.md) for a reference {:id :version}, or nil.
  With an account-id: only if that account may sell under it (a preset or its own custom licence).
  With nil: any existing licence, for public views."
  [{:keys [public-url]} _account-id {:keys [id version]}]
  (when-let [{:keys [name credit exclusive]} (when (= 1 version) (placeholder-presets id))]
    {:id id
     :version version
     :name name
     :kind "preset"
     :reviewed false
     :fields {:youtube true
              :monetization (not= id "free-credit")
              :advertising (contains? #{"commercial" "exclusive"} id)
              :credit credit
              :exclusive exclusive
              :term-months nil}
     :document-type "text"
     :document-sha256 nil
     :document-url (str public-url "/api/licences/" id "/versions/" version "/document")}))
