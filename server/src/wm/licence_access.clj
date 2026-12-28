;; Purchases reach the licence registry only through this namespace.
(ns wm.licence-access
  (:require [wm.licences :as licences]))

(defn licence
  "The full public Licence (API-store.md) for a reference {:id :version}, or nil.
  With an account-id: only if that account may sell under it (a preset or its own custom licence).
  With nil: any existing licence, for public views."
  [system account-id {:keys [id version]}]
  (if account-id
    (licences/usable-licence system account-id id version)
    (licences/licence system id version)))

(defn hold!
  "Within the transaction that stores a reference to it, keeps a licence from being deleted."
  [tx {:keys [id]}]
  (licences/hold! tx id))
