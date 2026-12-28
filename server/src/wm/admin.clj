(ns wm.admin
  "Operator command for the plan of an account (Readme.md, \"Plans\"). Uses WM_DB_URL like the server.

    clojure -M -m wm.admin plan <email>              show plan and usage
    clojure -M -m wm.admin plan <email> free|pro     change it"
  (:require [clojure.string :as str]
            [wm.auth :as auth]
            [wm.db :as db]
            [wm.plans :as plans]))

(def ^:private usage-text "usage: plan <email> [free|pro]")

(defn plan!
  "Shows, or with a new plan changes, the plan of the account. Returns {:out text} or {:error text}."
  [ds email new-plan]
  (let [email (auth/normalize-email email)
        {:keys [id plan]} (db/q1 ds ["SELECT id, plan FROM accounts WHERE email = ?" email])]
    (cond
      (nil? id) {:error (str "no account for " email)}
      (not (or (nil? new-plan) (contains? plans/plans new-plan)))
      {:error (str "no such plan: " new-plan " (" (str/join ", " (sort (keys plans/plans))) ")")}
      :else
      (do
        (when new-plan (db/q1 ds ["UPDATE accounts SET plan = ? WHERE id = ?" new-plan id]))
        (let [now (or new-plan plan)]
          {:out (str email ": " (if (= plan now) plan (str plan " -> " now)) ", "
                     (:used (plans/usage ds id)) " of " (get-in plans/plans [now :works]) " marked tracks")})))))

(defn -main
  [& [command email new-plan & more]]
  (let [{:keys [out error]}
        (if (or (not= "plan" command) (str/blank? email) more)
          {:error usage-text}
          (plan! (db/datasource (or (System/getenv "WM_DB_URL") "jdbc:postgresql://localhost:5439/wm?user=wm"))
                 email new-plan))]
    (when error (binding [*out* *err*] (println error)) (System/exit 1))
    (println out)))
