(ns wm.purchases
  "Purchase IDs: one more earmark ID per sale, pointing to the work, the licence version and the
  shop's opaque buyer ID. Work and purchase IDs share one ID space (earmark_ids in schema.sql)."
  (:require [next.jdbc :as jdbc]
            [wm.db :as db]
            [wm.licence-access :as licence-access]
            [wm.payload :as payload]
            [wm.plans :as plans])
  (:import (java.sql Timestamp)))

(def LicenceRef
  [:map [:id [:string {:min 1 :max 64}]] [:version [:int {:min 1 :max 1000000}]]])

(def NewPurchase
  ;; Postgres text cannot hold U+0000.
  [:map [:buyer-id [:re #"\A[^\x00]{1,64}\z"]] [:licence LicenceRef]])

(defn- licence-ref [row] {:id (:licence-id row) :version (:licence-version row)})

(defn- own-view
  "Purchase as its seller sees it."
  [system {:keys [id work-id buyer-id revoked-at created-at] :as row}]
  {:id (str id)
   :work-id (str work-id)
   :buyer-id buyer-id
   :licence (licence-access/licence system nil (licence-ref row))
   :revoked (some? revoked-at)
   :created-at (str (.toInstant ^Timestamp created-at))})

(defn- of-buyer
  [ds work-id buyer-id]
  (db/q1 ds ["SELECT * FROM purchases WHERE work_id = ? AND buyer_id = ?" work-id buyer-id]))

(defn- insert-with-new-id!
  "nil if the drawn ID is taken or the buyer got a purchase in the meantime."
  [{:keys [ds secret engine]} work-id buyer-id licence]
  (let [layout (payload/layouts engine)
        id (payload/random-work-id layout)]
    (jdbc/with-transaction [tx ds]
      (licence-access/hold! tx licence)
      (db/q1 tx ["INSERT INTO purchases (id, work_id, buyer_id, licence_id, licence_version, engine, payload_hex)
                  VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING RETURNING *"
                 id work-id buyer-id (:id licence) (:version licence) (name engine)
                 (payload/encode layout secret id)]))))

(defn- canonical-ref
  "One spelling per licence, so that references can be compared."
  [licence]
  (update licence :id #(str (or (parse-uuid %) %))))

(defn create!
  "Idempotent per work and buyer-id. Returns {:created purchase}, {:existing purchase} or
  {:error :not-found | :work-pending | :unknown-licence | :other-licence}. Throws the 402 of wm.plans
  for a new purchase the plan does not include."
  [{:keys [ds] :as system} account-id work-id {:keys [buyer-id licence]}]
  (let [licence (canonical-ref licence)
        work (db/q1 ds ["SELECT status FROM works WHERE id = ? AND account_id = ?" work-id account-id])]
    (cond
      (nil? work) {:error :not-found}
      (not= "final" (:status work)) {:error :work-pending}
      :else
      (loop [attempt 0]
        (if-let [row (of-buyer ds work-id buyer-id)]
          (if (= licence (licence-ref row))
            {:existing (own-view system row)}
            {:error :other-licence})
          (if-not (do (plans/check-purchase-ids! system account-id)
                      (licence-access/licence system account-id licence))
            {:error :unknown-licence}
            (if-let [row (insert-with-new-id! system work-id buyer-id licence)]
              {:created (own-view system row)}
              (if (< attempt 5)
                (recur (inc attempt))
                (throw (ex-info "earmark id space exhausted?" {}))))))))))

(defn list-own
  "The account's purchases, newest first; work-id nil means of all works."
  [{:keys [ds] :as system} account-id work-id]
  (->> (db/q ds ["SELECT p.* FROM purchases p JOIN works w ON w.id = p.work_id
                  WHERE w.account_id = ? AND (?::bigint IS NULL OR p.work_id = ?::bigint)
                  ORDER BY p.created_at DESC, p.id" account-id work-id work-id])
       (mapv #(own-view system %))))

(defn revoke!
  "Returns the revoked purchase, or nil if the account has no such purchase. Repeating is fine."
  [{:keys [ds] :as system} account-id id]
  (some->> (db/q1 ds ["UPDATE purchases p SET revoked_at = coalesce(p.revoked_at, now())
                       FROM works w
                       WHERE p.id = ? AND w.id = p.work_id AND w.account_id = ?
                       RETURNING p.*" id account-id])
           (own-view system)))

(defn resolve-id
  "What a detected purchase ID stands for: {:work-id n :purchase {...}} with the public part only
  (never the buyer-id), or nil."
  [{:keys [ds] :as system} id]
  (when-let [{:keys [work-id revoked-at] :as row}
             (db/q1 ds ["SELECT work_id, licence_id, licence_version, revoked_at FROM purchases WHERE id = ?" id])]
    {:work-id work-id
     :purchase {:id (str id)
                :licence (licence-access/licence system nil (licence-ref row))
                :revoked (some? revoked-at)}}))
