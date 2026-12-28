(ns wm.ui.licences
  "Licences: the page with presets and own licences, the picker in the record form, and the
  licence block on record cards. Versions are immutable; a change creates the next version."
  (:require [clojure.string :as str]
            [reagent.core :as r]
            [wm.ui.api :as api]
            [wm.ui.request :as req]))

;; ---------------------------------------------------------------------------
;; API

(def max-document-bytes (* 5 1024 1024))

(defn- load-presets
  []
  (.then (req/checked (api/request :get "/api/licences/presets")) (fn [b] (:licences b))))

(defn- load-own
  []
  (if (api/session)
    (.then (req/checked (api/request :get "/api/me/licences")) (fn [b] (:licences b)))
    (js/Promise.resolve [])))

(defn- load-version
  [{:keys [id version]}]
  (req/checked (api/request :get (str "/api/licences/" (js/encodeURIComponent id) "/versions/" version))))

(defn- save-licence
  "Without base a new licence, else the next version of base."
  [base body]
  (req/checked (api/request :post
                            (if base
                              (str "/api/me/licences/" (js/encodeURIComponent (:id base)) "/versions")
                              "/api/me/licences")
                            {:json body})))

(defn- delete-licence
  [{:keys [id]}]
  (req/checked (api/request :delete (str "/api/me/licences/" (js/encodeURIComponent id)))))

(defn- load-document-text
  [{:keys [document-url]}]
  (.then (js/fetch document-url)
         (fn [^js resp]
           (if (.-ok resp) (.text resp) (throw (js/Error. "document not available"))))))

;; ---------------------------------------------------------------------------
;; showing a licence

(defn reference
  "What a work record stores about its licence; the server adds the document hash itself."
  [licence]
  (when (:id licence) (select-keys licence [:id :version])))

(defn- same-version?
  [a b]
  (and (some? a) (some? b) (= (reference a) (reference b))))

(defn- fill-credit
  "Puts the track's artist and title into the placeholders of a credit text."
  [text track]
  (str/replace text #"\{(artist|title)\}" (fn [[placeholder k]] (get track (keyword k) placeholder))))

(defn- term-text
  [months]
  (cond (nil? months) "Unlimited"
        (= 1 months) "1 month"
        :else (str months " months")))

(defn- terms
  [{:keys [youtube monetization advertising credit credit-text exclusive term-months]} track]
  (let [allowed (fn [v] (if v "Allowed" "Not allowed"))]
    [:dl.terms
     [:dt "YouTube videos"] [:dd (allowed youtube)]
     [:dt "Monetised videos"] [:dd (allowed monetization)]
     [:dt "Advertising"] [:dd (allowed advertising)]
     [:dt "Credit"] [:dd (cond (not credit) "Not required"
                               (str/blank? credit-text) "Required"
                               :else [:<> "Required: “" (fill-credit credit-text track) "”"])]
     [:dt "Exclusive"] [:dd (if exclusive "Yes, no more licences are sold after this one" "No, others can license it too")]
     [:dt "Duration"] [:dd (term-text term-months)]]))

(defn- review-label
  [{:keys [kind reviewed]}]
  (cond (= "custom" kind) [:span.badge "Custom licence, not reviewed by earmark"]
        (not reviewed) [:span.badge.draft "Draft, not yet reviewed"]))

(defn- document-link
  [{:keys [document-url document-type name version]}]
  [:a {:href document-url :rel "noopener"
       :aria-label (str "Licence document of " name ", version " version)}
   "Licence document (" (if (= "pdf" document-type) "PDF" "text") ")"])

(defn- licence-block
  "Track (optional): {:artist :title} for the credit text. revoked? hides what no longer applies."
  [{:keys [name version fields] :as licence} & [{:keys [track revoked?]}]]
  [:div.licence
   [:div [:strong name] " · version " version]
   [review-label licence]
   (if revoked?
     [:p.revoked [:strong "Revoked."] " This licence no longer applies to this copy."]
     [terms fields track])
   [:div.small [document-link licence] (when-not revoked? ". It prevails over this summary.")]])

(defn record-licence
  "Rows for the <dl> of a record card. work carries the full :licence, a lookup of a purchase ID
  also :purchase. Old records only have the free-text :license."
  [{:keys [record licence licences purchase]}]
  (let [{:keys [license]} record
        bought (:licence purchase)
        revoked? (boolean (:revoked purchase))
        track-licence (when-not (and (same-version? licence bought) (not revoked?)) licence)]
    [:<>
     (when purchase
       [:<> [:dt "This copy"]
        [:dd.wide (if bought
                    [licence-block bought {:track record :revoked? revoked?}]
                    (if revoked? "Licence revoked" "Sold individually"))]])
     (when track-licence
       [:<> [:dt (if purchase "Track offered under" "Licence")]
        [:dd.wide [licence-block track-licence {:track record}]]])
     (when (seq licences)
       [:<> [:dt "Offered under"]
        [:dd.wide
         (when-not purchase
           [:p.small "This is what the seller offers. The mark does not say whether somebody bought a licence, or which one."])
         (for [l licences]
           ^{:key (str (:id l) "@" (:version l))} [licence-block l {:track record}])]])
     (when (and (:licence record) (nil? licence))
       [:<> [:dt "Licence"] [:dd "Version " (get-in record [:licence :version]) " (details not available)"]])
     (when license
       [:<> [:dt (if (or licence (:licence record) (seq licences)) "Usage note" "Licence")] [:dd license]])]))

(defn purchase-banner
  "Below the lookup status: whether the licence bought with this copy still holds."
  [{:keys [revoked] :as purchase}]
  (when purchase
    (if revoked
      [:div.banner.warn [:strong "Licence revoked."]
       " This copy was sold individually and its licence was revoked, for example after a refund."]
      [:div.banner.ok [:strong "Individually sold copy."] " Its licence has not been revoked."])))

;; ---------------------------------------------------------------------------
;; picker in the record form

(defn- option-value
  [{:keys [id version]}]
  (str id "@" version))

(defn- option-label
  [{:keys [name version kind reviewed]}]
  (str name ", version " version (when (and (= "preset" kind) (not reviewed)) " (draft)")))

(defn picker
  "Select for the record form. form is the form's atom; the choice goes to :licence. A record keeps
  the exact version it was saved with until another one is picked."
  [form]
  (let [saved (:licence @form)
        state (r/atom {:loading true})
        load! (fn []
                (swap! state assoc :loading true :error nil)
                (let [failed (fn [e] (swap! state assoc :error (req/error-text e)) nil)]
                  (-> (js/Promise.all
                       #js [(.catch (load-presets) failed)
                            (.catch (load-own) failed)
                            (if saved (.catch (load-version saved) failed) (js/Promise.resolve nil))])
                      (.then (fn [[presets own current]]
                               (swap! state assoc :loading false :presets presets :own own
                                      :current current))))))]
    (load!)
    (fn [form]
      (let [{:keys [loading error presets own current]} @state
            listed (concat presets own)
            chosen (:licence @form)
            ;; The saved version may be outdated or impossible to load; it stays selectable.
            current (when (and saved (not-any? #(same-version? saved %) listed))
                      (or current (assoc saved :name "Current licence")))
            all (cond->> listed current (cons current))
            details (first (filter #(and (:fields %) (same-version? chosen %)) all))
            options (fn [licences]
                      (for [l licences]
                        ^{:key (option-value l)} [:option {:value (option-value l)} (option-label l)]))]
        [:div.picker
         [:label "Licence (optional)"
          [:select {:value (if chosen (option-value chosen) "")
                    :disabled loading
                    :on-change (fn [e]
                                 (let [v (.. e -target -value)]
                                   (swap! form assoc :licence
                                          (reference (first (filter #(= v (option-value %)) all))))))}
           [:option {:value ""} (if loading "Loading licences…" "No licence")]
           (when current [:optgroup {:label "Saved with this record"} (options [current])])
           (when (seq own) [:optgroup {:label "Your licences"} (options own)])
           (when (seq presets) [:optgroup {:label "Presets"} (options presets)])]]
         (when (and (nil? chosen) (seq (:licences @form)))
           [:p.small "This track is offered under " (count (:licences @form)) " licences, set by your shop. "
            "They stay as they are unless you pick one licence here."])
         (when details
           [:div.card.slim [licence-block details {:track (into {} (remove (comp str/blank? val))
                                                                (select-keys @form [:artist :title]))}]])
         (when error
           [:div.banner.warn {:role "alert"} "Some licences could not be loaded: " error " "
            [:button.plain {:type "button" :on-click load!} "Try again"]])]))))

;; ---------------------------------------------------------------------------
;; upload form

(defn- base64
  [^js file]
  (js/Promise.
   (fn [resolve reject]
     (let [reader (js/FileReader.)]
       (set! (.-onload reader) (fn [_] (resolve (second (str/split (.-result reader) #"," 2)))))
       (set! (.-onerror reader) (fn [_] (reject (ex-info "The file could not be read." {}))))
       (.readAsDataURL reader file)))))

(defn- plain-text
  "Text of UTF-8 bytes, nil if they are something else (a Word file, an image)."
  [bytes]
  (try (let [s (.decode (js/TextDecoder. "utf-8" #js {:fatal true}) bytes)]
         (when-not (str/includes? s "\u0000") s))
       (catch :default _ nil)))

(defn- check-size
  [size]
  (when (> size max-document-bytes)
    (throw (ex-info "The document is larger than 5 MB." {}))))

(defn- file-document
  "Promise of the API's document for a PDF or plain text file. The content decides, not the name."
  [^js file]
  (if (> (.-size file) max-document-bytes)
    (js/Promise.reject (ex-info "The document is larger than 5 MB." {}))
    (.then (.arrayBuffer file)
           (fn [buffer]
             (let [bytes (js/Uint8Array. buffer)
                   text (plain-text bytes)]
               (cond
                 (= "%PDF-" (apply str (map char (array-seq (.subarray bytes 0 5)))))
                 (.then (base64 file) (fn [b] {:type "pdf" :base64 b}))
                 (nil? text) (throw (ex-info "Please choose a PDF or a plain text file." {}))
                 (str/blank? text) (throw (ex-info "The document is empty." {}))
                 :else {:type "text" :text text}))))))

(defn- text-document
  [text]
  (js/Promise.
   (fn [resolve _]
     (when (str/blank? text) (throw (ex-info "The document is empty." {})))
     (check-size (.-size (js/Blob. #js [text])))
     (resolve {:type "text" :text text}))))

(defn- api-fields
  [{:keys [term months credit-text] :as form}]
  (cond-> (assoc (select-keys form [:youtube :monetization :advertising :credit :exclusive])
                 :term-months (when (= :months term) (js/parseInt months 10)))
    (and (:credit form) (not (str/blank? credit-text))) (assoc :credit-text (str/trim credit-text))))

(defn- form-values
  "Form state for a new licence (nothing preselected) or the next version of base."
  [{:keys [name fields document-type] :as base}]
  (if base
    (merge {:credit-text ""} fields
           {:name name
            :term (if (:term-months fields) :months :unlimited)
            :months (str (:term-months fields))
            :source (if (= "pdf" document-type) :file :text)})
    {:name "" :credit-text "" :months "" :source :file}))

(defn- choice
  "Radio group writing one of the option values to k. Uncontrolled: Reagent renders a frame after the
  click, and React would show the old choice until then."
  [form k legend options]
  [:fieldset.choice
   [:legend legend]
   (for [[value label] options]
     ^{:key label}
     [:label [:input {:type "radio" :name (str "licence-" (name k)) :required true
                      :default-checked (= value (get @form k))
                      :on-change #(swap! form assoc k value)}]
      label])])

(defn- document-input
  [form base text-loading?]
  (if (= :file (:source @form))
    [:label "PDF or plain text file, up to 5 MB"
     [:input {:type "file" :required true :accept ".pdf,.txt,.md,application/pdf,text/plain"
              :on-change #(swap! form assoc :file (aget (.. % -target -files) 0))}]
     (when (= "pdf" (:document-type base))
       [:span.hint "Every version has its own document: choose the PDF again even if only the fields changed."])]
    ;; Uncontrolled like the record form; the key remounts it once the previous text has arrived.
    ^{:key (str text-loading?)}
    [:label "Licence text"
     [:textarea.tall {:required true :disabled text-loading?
                      :placeholder (when text-loading? "Loading the previous text…")
                      :default-value (:text @form)
                      :on-change #(swap! form assoc :text (.. % -target -value))}]]))

(defn- licence-form
  [{:keys [base]}]
  (let [form (r/atom (form-values base))
        state (r/atom {:text-loading? (= "text" (:document-type base))})]
    (when (:text-loading? @state)
      (-> (load-document-text base)
          (.then (fn [text] (swap! form assoc :text text)))
          (.catch (fn [_] (swap! state assoc :error "The previous text could not be loaded. Please paste it again.")))
          (.then (fn [] (swap! state assoc :text-loading? false)))))
    (fn [{:keys [base on-saved on-cancel]}]
      (let [{:keys [busy error text-loading?]} @state
            allowed [[true "Allowed"] [false "Not allowed"]]]
        [:form {:on-submit
                (fn [e]
                  (.preventDefault e)
                  (when-not (:busy @state)
                    (swap! state assoc :busy true :error nil)
                    (let [{:keys [source file text] :as values} @form]
                      (-> (if (= :file source) (file-document file) (text-document text))
                          (.then (fn [document]
                                   (save-licence base {:name (str/trim (:name values))
                                                       :fields (api-fields values)
                                                       :document document})))
                          (.then on-saved)
                          (.catch (fn [e] (swap! state assoc :busy false :error (req/error-text e))))))))}
         [:h1 {:tab-index -1 :ref req/focus-ref}
          (if base (str "New version of “" (:name base) "”") "Add your own licence")]
         (when base
           [:p "This becomes version " (inc (:version base)) ". Tracks and sales with an earlier version keep it."])
         [:label "Name" [:input {:default-value (:name @form) :required true :max-length 200
                                 :placeholder "e.g. Podcast licence"
                                 :on-change #(swap! form assoc :name (.. % -target -value))}]]
         [:h2 "Document"]
         [:div.banner.warn [:strong "The document is public."]
          " Anyone who looks up a track with this licence can download it. Don't upload private "
          "contracts or anything with a buyer's name. A saved version can't be changed, and a licence used by a track or a sale can't be deleted."]
         [choice form :source "How do you want to add it?" [[:file "Upload a file"] [:text "Write or paste text"]]]
         [document-input form base text-loading?]
         [:h2 "Summary of the terms"]
         [:p "Shown in plain words next to your tracks. "
          [:strong "If the summary and the document disagree, the document prevails."]]
         [choice form :youtube "Use in YouTube videos" allowed]
         [choice form :monetization "Use in monetised videos" allowed]
         [choice form :advertising "Use in advertising" allowed]
         [choice form :credit "Credit" [[true "Required"] [false "Not required"]]]
         (when (:credit @form)
           [:label "Credit text (optional)"
            [:input {:default-value (:credit-text @form) :max-length 300 :placeholder "Music: {artist} – {title}"
                     :on-change #(swap! form assoc :credit-text (.. % -target -value))}]
            [:span.hint "{artist} and {title} are filled in for each track."]])
         [choice form :exclusive "Exclusive" [[true "Yes, for one licensee only"] [false "No, others can license it too"]]]
         [choice form :term "Duration" [[:unlimited "Unlimited"] [:months "Limited"]]]
         (when (= :months (:term @form))
           [:label "Number of months"
            [:input.short {:type "number" :min 1 :max 1200 :step 1 :required true
                           :default-value (:months @form)
                           :on-change #(swap! form assoc :months (.. % -target -value))}]])
         [req/error-banner error]
         [:div.row.actions
          [:button {:disabled (or busy text-loading?)} (cond busy "Saving…" base "Save new version" :else "Save licence")]
          [:button.secondary {:type "button" :on-click on-cancel} "Cancel"]]]))))

;; ---------------------------------------------------------------------------
;; page

(defn- own-licence
  "Card of an own licence. Deleting asks first; the server refuses it for a licence in use."
  [_]
  (let [state (r/atom {})]
    (fn [{:keys [licence on-new-version on-deleted]}]
      (let [{:keys [name]} licence
            {:keys [confirming kept busy error]} @state]
        [:div.card
         [licence-block licence]
         (if confirming
           [:div.banner.warn {:role "group" :aria-label (str "Delete " name "?")}
            [:strong "Delete “" name "” with all its versions?"] " This can't be undone. "
            "It only works if no track and no sale has ever used it."
            [:div.row.actions
             [:button.danger {:ref req/focus-ref :disabled busy
                              :on-click (fn []
                                          (swap! state assoc :busy true :error nil)
                                          (-> (delete-licence licence)
                                              (.then #(on-deleted licence))
                                              (.catch (fn [e] (reset! state {:confirming true :error (req/error-text e)})))))}
              (if busy "Deleting…" "Delete licence")]
             [:button.secondary {:on-click #(reset! state {:kept true}) :disabled busy} "Keep it"]]
            (when error [:p {:role "alert"} error])]
           [:div.row.actions
            [:button.secondary {:on-click #(on-new-version licence) :aria-label (str "New version of " name)}
             "New version"]
            [:button.secondary {:on-click #(reset! state {:confirming true})
                                :ref (when kept req/focus-ref)
                                :aria-label (str "Delete " name)}
             "Delete"]])]))))

(defn page
  "nav: navigation of the account pages. sign-in: link shown to visitors. on-signed-out: called when
  the session has expired."
  [{:keys [on-signed-out]}]
  (let [state (r/atom {:loading true})
        load! (fn []
                (-> (js/Promise.all #js [(load-presets) (load-own)])
                    (.then (fn [[presets own]]
                             (swap! state assoc :loading false :error nil :presets presets :own own)))
                    (.catch (fn [e]
                              (if (req/signed-out? e)
                                (on-signed-out)
                                (swap! state assoc :loading false :error (req/error-text e)))))))
        open-form! (fn [base] (swap! state assoc :form {:base base} :saved nil :deleted nil))]
    (load!)
    (fn [{:keys [nav sign-in]}]
      (let [{:keys [loading error presets own form saved deleted]} @state]
        [:main
         nav
         (if form
           [licence-form {:base (:base form)
                          :on-cancel #(swap! state assoc :form nil :returned true)
                          :on-saved (fn [licence] (swap! state assoc :form nil :returned false :saved licence) (load!))}]
           [:<>
            [:h1 (when (:returned @state) {:tab-index -1 :ref req/focus-ref}) "Licences"]
            [:p.lead "Pick a licence when you mark a track or edit its record. Anyone who looks up the track sees it."]
            (when saved
              [:div.banner.ok {:role "status" :tab-index -1 :ref req/focus-ref}
               [:strong "Saved."] " " (:name saved) ", version " (:version saved)])
            (when deleted
              ^{:key (:id deleted)}
              [:div.banner.ok {:role "status" :tab-index -1 :ref req/focus-ref}
               [:strong "Deleted."] " " (:name deleted)])
            (if loading
              [:p "Loading…"]
              [:<>
               (when error
                 [:div.banner.warn {:role "alert"} error " "
                  [:button.plain {:type "button" :on-click load!} "Try again"]])
               [:section
                [:div.row.between
                 [:h2 "Your licences"]
                 (when (api/session)
                   [:button {:on-click #(open-form! nil)} "Add your own licence"])]
                (cond
                  (not (api/session)) [:p sign-in " to add your own."]
                  (and (empty? own) (not error)) [:p "None yet. You can upload your own licence as a PDF or text."])
                (for [{:keys [id] :as licence} own]
                  ^{:key id}
                  [own-licence {:licence licence
                                :on-new-version open-form!
                                :on-deleted (fn [l] (swap! state assoc :deleted l :saved nil) (load!))}])]
               (when (seq presets)
                 [:section
                  [:h2 "Presets"]
                  (when (some (complement :reviewed) presets)
                    [:div.banner.warn [:strong "These presets are drafts."]
                     " Their texts have not been reviewed yet. Read the document before you rely on one."])
                  (for [{:keys [id] :as licence} presets]
                    ^{:key id} [:div.card [licence-block licence]])])])])]))))
