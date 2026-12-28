(ns wm.keys
  "API keys for programs such as the WordPress plugin. A key is shown once; only its SHA-256 is
  stored. Scopes: `read` (GET on own data, video reports) and `store` (everything a session may do,
  except managing keys)."
  (:require [clojure.string :as str]
            [next.jdbc :as jdbc]
            [wm.auth :as auth]
            [wm.db :as db]
            [wm.refusal :refer [refuse!]]))

(def prefix "emk_")

(def max-keys-per-account 20)

(def NewKey
  [:map
   [:name [:and [:string {:max 100}] [:re #"^[^\u0000]*[^\s\u0000][^\u0000]*$"]]]
   [:scopes [:vector {:min 1 :max 10} [:enum "read" "store"]]]])

(defn- entry
  [{:keys [id name scopes created-at last-used-at]}]
  {:id (str id)
   :name name
   :scopes scopes
   :created-at (db/iso-time created-at)
   :last-used-at (db/iso-time last-used-at)})

(defn create!
  "Returns the entry plus :key, the only time the key itself is available."
  [{:keys [ds]} account-id {:keys [name scopes]}]
  (let [k (str prefix (auth/random-token))
        row (jdbc/with-transaction [tx ds]
              (db/lock-account! tx account-id)
              (when (<= max-keys-per-account
                        (:n (db/q1 tx ["SELECT count(*) AS n FROM api_keys
                                        WHERE account_id = ? AND revoked_at IS NULL" account-id])))
                (refuse! 409 (str "You can have at most " max-keys-per-account
                                  " API keys. Revoke one you don't use first.")))
              (db/q1 tx ["INSERT INTO api_keys (account_id, name, key_hash, scopes)
                          VALUES (?, ?, ?, string_to_array(?, ','))
                          RETURNING id, name, scopes, created_at, last_used_at"
                         account-id (str/trim name) (auth/sha256 k) (str/join "," (distinct scopes))]))]
    (assoc (entry row) :key k)))

(defn list-own
  "The account's keys that are not revoked, newest first."
  [{:keys [ds]} account-id]
  (mapv entry (db/q ds ["SELECT id, name, scopes, created_at, last_used_at FROM api_keys
                         WHERE account_id = ? AND revoked_at IS NULL ORDER BY created_at DESC" account-id])))

(defn revoke!
  "True if the account had such a key."
  [{:keys [ds]} account-id id]
  (some? (db/q1 ds ["UPDATE api_keys SET revoked_at = now()
                     WHERE id = ? AND account_id = ? AND revoked_at IS NULL RETURNING id" id account-id])))

(defn key-access
  "{:account-id :scopes} for a valid key, or nil. Records the use."
  [{:keys [ds]} token]
  (when (some-> token (str/starts-with? prefix))
    (when-let [row (db/q1 ds ["UPDATE api_keys SET last_used_at = now()
                               WHERE key_hash = ? AND revoked_at IS NULL
                               RETURNING account_id, scopes" (auth/sha256 token)])]
      (update row :scopes set))))
