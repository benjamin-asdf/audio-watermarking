(ns wm.plans
  "Plans (SPEC-store.md, \"Plans\"): what an account may add. A limit only refuses new things; whatever
  exists stays usable, also above the limit. Nothing is refused unless (:enforce-plans system).
  The plan of an account is changed with wm.admin."
  (:require [wm.db :as db]
            [wm.refusal :refer [refuse!]]))

(def plans
  {"free" {:label "Free" :works 10 :purchase-ids false}
   "pro" {:label "Pro" :works 300 :purchase-ids true}})

(defn usage
  "{:plan :used}: the account's plan and its final works."
  [ds account-id]
  (db/q1 ds ["SELECT plan, (SELECT count(*) FROM works WHERE account_id = a.id AND status = 'final') AS used
              FROM accounts a WHERE id = ?" account-id]))

(defn view
  "Limit and purchase-ids are what the plan includes, also while nothing is enforced."
  [{:keys [ds enforce-plans]} account-id]
  (let [{:keys [plan used]} (usage ds account-id)
        {:keys [works purchase-ids]} (plans plan)]
    {:plan plan :enforced (boolean enforce-plans) :works {:used used :limit works} :purchase-ids purchase-ids}))

(defn check-work!
  "Refuses when the account cannot register one more work. This is certain only in a transaction (as
  ds) that holds the account's lock (db/lock-account!); without, it spares a pointless upload."
  [{:keys [enforce-plans]} ds account-id]
  (when enforce-plans
    (let [{:keys [plan used]} (usage ds account-id)
          {:keys [label works]} (plans plan)]
      (when (<= works used)
        (refuse! 402 (str "The " label " plan includes " works " marked tracks, and you have " used
                          ". Your existing tracks stay registered.")
                 {:limit "works"})))))

(defn check-purchase-ids!
  [{:keys [ds enforce-plans]} account-id]
  (when enforce-plans
    (let [{:keys [label purchase-ids]} (plans (:plan (usage ds account-id)))]
      (when-not purchase-ids
        (refuse! 402 (str "The " label " plan does not include purchase IDs. Existing ones stay valid.")
                 {:limit "purchase-ids"})))))
