(ns wm.licences
  "Licences: presets (code and text files, no owner) and custom ones (uploaded by an account).
  Versions are immutable. A changed preset text is a new version in a new file: works and sales
  refer to the old one by its document hash."
  (:require [clojure.java.io :as io]
            [clojure.string :as str]
            [next.jdbc :as jdbc]
            [wm.db :as db]
            [wm.refusal :refer [refuse!]])
  (:import (java.security MessageDigest)
           (java.util Base64 HexFormat)))

(def max-document-bytes (* 5 1024 1024))

(def max-licences-per-account 50)

(def max-documents-per-account
  "All versions of all custom licences together."
  (* 100 1024 1024))

(def ^:private no-nul
  "Postgres text and jsonb cannot hold U+0000."
  [:re #"^[^\u0000]*$"])

(def Fields
  [:map
   [:youtube :boolean]
   [:monetization :boolean]
   [:advertising :boolean]
   [:credit :boolean]
   [:credit-text {:optional true} [:maybe [:and [:string {:max 500}] no-nul]]]
   [:exclusive :boolean]
   [:term-months [:maybe [:int {:min 1 :max 1200}]]]])

(def NewLicence
  [:map
   [:name [:and [:string {:max 200}] [:re #"^[^\u0000]*[^\s\u0000][^\u0000]*$"]]]
   [:fields Fields]
   [:document [:multi {:dispatch :type}
               ["text" [:map [:type [:= "text"]] [:text :string]]]
               ["pdf" [:map [:type [:= "pdf"]] [:base64 :string]]]]]])

(def Ref
  "How a work record names its licence. The server fills in document-sha256; a client that sends a
  record back as it read it may include it."
  [:map
   [:id [:string {:min 1 :max 64}]]
   [:version [:int {:min 1 :max 1000000}]]
   [:document-sha256 {:optional true} [:re #"^[0-9a-f]{64}$"]]])

(defn- sha256-hex
  [^bytes b]
  (.formatHex (HexFormat/of) (.digest (MessageDigest/getInstance "SHA-256") b)))

;; ---- presets

(def ^:private credit-line "Music: {artist} – {title}")

(defn- preset
  [id version name fields]
  (let [document (.getBytes ^String (slurp (io/resource (str "licences/" id "-v" version ".txt"))
                                           :encoding "UTF-8")
                            "UTF-8")]
    {:id id :version version :name name :kind "preset"
     ;; Drafts. Turns true only once a lawyer has checked exactly this version.
     :reviewed false
     :fields fields
     :document-type "text" :document document :document-sha256 (sha256-hex document)}))

(def presets
  "Every version ever published, oldest first within an id. Never edit or remove one, add a new version."
  [(preset "free-credit" 1 "Free with credit"
           {:youtube true :monetization false :advertising false
            :credit true :credit-text credit-line :exclusive false :term-months nil})
   (preset "creator" 1 "Creator"
           {:youtube true :monetization true :advertising false
            :credit true :credit-text credit-line :exclusive false :term-months nil})
   (preset "commercial" 1 "Commercial"
           {:youtube true :monetization true :advertising true
            :credit false :exclusive false :term-months nil})
   (preset "exclusive" 1 "Exclusive"
           {:youtube true :monetization true :advertising true
            :credit false :exclusive true :term-months nil})])

(def ^:private preset-ids (distinct (map :id presets)))

;; ---- reading

(defn- custom-row
  "One version of a custom licence, the newest without a version. Without the document itself."
  [ds id version]
  (when-let [uuid (parse-uuid id)]
    (db/q1 ds ["SELECT v.licence_id, v.version, v.name, v.fields, v.document_type, v.document_sha256, l.account_id
                FROM licence_versions v JOIN licences l ON l.id = v.licence_id
                WHERE v.licence_id = ? AND v.version = coalesce(?::int, v.version)
                ORDER BY v.version DESC LIMIT 1" uuid version])))

(defn- custom
  ;; The kebab-case row builder splits off digits: document_sha256 arrives as :document-sha-256.
  [{:keys [licence-id document-sha-256] :as row}]
  (-> (select-keys row [:version :name :fields :document-type :account-id])
      (assoc :id (str licence-id) :kind "custom" :reviewed false :document-sha256 document-sha-256)))

(defn- find-licence
  "Internal form, with :document (presets) or :account-id (custom); nil when there is none."
  [ds id version]
  (if (some #{id} preset-ids)
    (last (filter #(and (= id (:id %)) (or (nil? version) (= version (:version %)))) presets))
    (some-> (custom-row ds id version) custom)))

(defn- view
  "The public Licence of the API."
  [{:keys [public-url]} {:keys [id version] :as licence}]
  (-> (select-keys licence [:id :version :name :kind :reviewed :fields :document-type :document-sha256])
      (assoc :document-url (str public-url "/api/licences/" id "/versions/" version "/document"))))

(defn licence
  "Licence by id and version, the latest without a version; nil when there is none."
  ([system id] (licence system id nil))
  ([system id version] (some->> (find-licence (:ds system) id version) (view system))))

(defn usable-licence
  "Like licence, but only one the account may attach to its works and sales: a preset or its own."
  [system account-id id version]
  (when-let [l (find-licence (:ds system) id version)]
    (when (or (= "preset" (:kind l)) (= account-id (:account-id l)))
      (view system l))))

(defn latest-presets
  [system]
  (mapv #(licence system %) preset-ids))

(defn list-own
  "The account's custom licences in their latest versions, newest licence first."
  [{:keys [ds] :as system} account-id]
  (->> (db/q ds ["SELECT v.licence_id, v.version, v.name, v.fields, v.document_type, v.document_sha256
                  FROM licences l JOIN LATERAL (SELECT * FROM licence_versions
                    WHERE licence_id = l.id ORDER BY version DESC LIMIT 1) v ON true
                  WHERE l.account_id = ? ORDER BY l.created_at DESC" account-id])
       (mapv #(view system (custom %)))))

(defn document
  "{:bytes :type :filename} of one version, or nil."
  [{:keys [ds]} id version]
  (when-let [{:keys [id name kind document-type document]} (find-licence ds id version)]
    {:bytes (or document
                (:document (db/q1 ds ["SELECT document FROM licence_versions WHERE licence_id = ? AND version = ?"
                                      (parse-uuid id) version])))
     :type document-type
     :filename (str (if (= "preset" kind) (str "earmark-" id) (str/replace name #"[^\w .()-]" "_"))
                    "-v" version (if (= "pdf" document-type) ".pdf" ".txt"))}))

(defn- completed-ref
  "The reference with the document hash; nil when the account may not use that licence."
  [system account-id licence]
  (let [{:keys [id version document-sha256] :as l}
        (usable-licence system account-id (:id licence) (:version licence))]
    (when (and l (= document-sha256 (:document-sha256 licence document-sha256)))
      {:id id :version version :document-sha256 document-sha256})))

(defn with-licence
  "The work record with its licence reference(s) completed by the document hashes, so the record's
  timestamp covers the documents. nil when the account may not use one of them."
  [system account-id {:keys [licence licences] :as record}]
  (let [complete #(completed-ref system account-id %)]
    (cond
      (and licence licences) (refuse! 422 "Send either licence or licences, not both.")
      licence (when-let [l (complete licence)] (assoc record :licence l))
      licences (let [ls (map complete licences)]
                 (when (every? some? ls) (assoc record :licences (vec (distinct ls)))))
      :else record)))

;; ---- custom licences

(defn- pdf?
  [^bytes b]
  (let [magic (.getBytes "%PDF-" "US-ASCII")]
    (and (<= (alength magic) (alength b))
         (java.util.Arrays/equals magic (java.util.Arrays/copyOf b (alength magic))))))

(defn- document-bytes
  "Bytes of an uploaded document; refused when it is not acceptable."
  ^bytes [{:keys [type text base64]}]
  (let [b (if (= "pdf" type)
            (try (.decode (Base64/getDecoder) ^String base64)
                 (catch IllegalArgumentException _ (refuse! 400 "The document is not valid base64.")))
            (.getBytes ^String text "UTF-8"))]
    (cond
      (< max-document-bytes (alength ^bytes b)) (refuse! 413 "The document is larger than 5 MB.")
      (and (= "pdf" type) (not (pdf? b))) (refuse! 400 "The document is not a PDF file.")
      (and (= "text" type) (str/blank? text)) (refuse! 400 "The document is empty.")
      :else b)))

(defn- check-space!
  "Refuses new-bytes more that exceed the account's limit. Needs the account's lock."
  [tx account-id new-bytes]
  (let [{:keys [stored]} (db/q1 tx ["SELECT coalesce(sum(octet_length(v.document)), 0) AS stored
                                     FROM licence_versions v JOIN licences l ON l.id = v.licence_id
                                     WHERE l.account_id = ?" account-id])]
    (when (< max-documents-per-account (+ (long stored) new-bytes))
      (refuse! 409 (str "The documents of your licences may take " (quot max-documents-per-account 1048576)
                        " MB in total. Delete a licence you don't use first.")))))

(defn- insert-version!
  [tx id version {:keys [name fields document]} ^bytes b]
  (db/q1 tx ["INSERT INTO licence_versions (licence_id, version, name, fields, document_type, document, document_sha256)
              VALUES (?, ?, ?, ?, ?, ?, ?)"
             id version (str/trim name)
             (db/jsonb (cond-> fields (nil? (:credit-text fields)) (dissoc :credit-text)))
             (:type document) b (sha256-hex b)]))

(defn create!
  "Stores version 1 of a new custom licence; refused for a bad document or beyond the account's limits."
  [{:keys [ds] :as system} account-id new-licence]
  (let [b (document-bytes (:document new-licence))
        id (jdbc/with-transaction [tx ds]
             (db/lock-account! tx account-id)
             (when (<= max-licences-per-account
                       (:n (db/q1 tx ["SELECT count(*) AS n FROM licences WHERE account_id = ?" account-id])))
               (refuse! 409 (str "You can have at most " max-licences-per-account
                                 " own licences. Delete one you don't use first.")))
             (check-space! tx account-id (alength b))
             (let [{:keys [id]} (db/q1 tx ["INSERT INTO licences (account_id) VALUES (?) RETURNING id" account-id])]
               (insert-version! tx id 1 new-licence b)
               id))]
    (licence system (str id) 1)))

(defn add-version!
  "Stores the next version of the account's own licence; nil if it has no such licence."
  [{:keys [ds] :as system} account-id id new-licence]
  (when-let [uuid (parse-uuid id)]
    (let [b (document-bytes (:document new-licence))
          version (jdbc/with-transaction [tx ds]
                    (db/lock-account! tx account-id)
                    ;; The row lock makes concurrent uploads take consecutive versions.
                    (when (db/q1 tx ["SELECT id FROM licences WHERE id = ? AND account_id = ? FOR UPDATE"
                                     uuid account-id])
                      (check-space! tx account-id (alength b))
                      (let [{:keys [v]} (db/q1 tx ["SELECT max(version) + 1 AS v FROM licence_versions
                                                    WHERE licence_id = ?" uuid])]
                        (insert-version! tx uuid v new-licence b)
                        v)))]
      (when version (licence system (str uuid) version)))))

;; ---- deleting

(defn hold!
  "Within the transaction tx that stores a reference to the licence: it cannot be deleted before tx
  ends. Refused when it is gone already. Presets have no row and need none."
  [tx id]
  (when-let [uuid (parse-uuid id)]
    (when-not (db/q1 tx ["SELECT id FROM licences WHERE id = ? FOR KEY SHARE" uuid])
      (refuse! 422 "This licence does not exist or belongs to another account."))))

(defn- used?
  "Whether any version of a work record or any purchase refers to the licence. Only its owner's can."
  [tx account-id uuid]
  (some? (db/q1 tx ["SELECT 1 AS x FROM works w JOIN work_versions v ON v.work_id = w.id
                     WHERE w.account_id = ? AND (v.record -> 'licence' ->> 'id' = ?
                       OR v.record -> 'licences' @> jsonb_build_array(jsonb_build_object('id', ?::text)))
                     UNION ALL
                     SELECT 1 FROM works w JOIN purchases p ON p.work_id = w.id
                     WHERE w.account_id = ? AND p.licence_id = ?
                     LIMIT 1" account-id (str uuid) (str uuid) account-id (str uuid)])))

(defn delete!
  "Removes the account's own licence with all versions and documents. Returns :deleted, :used, or nil
  if it has no such licence."
  [{:keys [ds]} account-id id]
  (when-let [uuid (parse-uuid id)]
    (jdbc/with-transaction [tx ds]
      ;; Waits for transactions that hold! the licence, and makes later ones wait: used? sees them all.
      (when (db/q1 tx ["SELECT id FROM licences WHERE id = ? AND account_id = ? FOR UPDATE" uuid account-id])
        (if (used? tx account-id uuid)
          :used
          (do (db/q1 tx ["DELETE FROM licence_versions WHERE licence_id = ?" uuid])
              (db/q1 tx ["DELETE FROM licences WHERE id = ?" uuid])
              :deleted))))))
