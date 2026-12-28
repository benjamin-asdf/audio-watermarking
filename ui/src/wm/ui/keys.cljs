(ns wm.ui.keys
  "API keys page. A new key exists only in this page's state, until it is dismissed or the page is left."
  (:require [clojure.string :as str]
            [reagent.core :as r]
            [wm.ui.api :as api]
            [wm.ui.request :as req]))

(def ^:private access-levels
  ;; store covers everything a session may do; read is sent along so that a store key passes checks
  ;; for either scope.
  {:store {:scopes ["read" "store"] :label "Store access"
           :hint "Read and change your works, licences and sales. The WordPress plugin needs this."}
   :read {:scopes ["read"] :label "Read only"
          :hint "Read your own data and report YouTube videos."}})

(defn- access-label
  [scopes]
  (:label (access-levels (if (some #{"store"} scopes) :store :read))))

(defn- select-text!
  [^js el]
  (.selectAllChildren (js/window.getSelection) el))

(defn- copy!
  "Promise that rejects where the clipboard is not available (plain http, denied permission)."
  [text]
  (if-let [^js clipboard (.-clipboard js/navigator)]
    (.writeText clipboard text)
    (js/Promise.reject (js/Error. "no clipboard"))))

(defn- new-key
  [_]
  (let [copied (r/atom nil)
        element (atom nil)]
    (fn [{:keys [created on-dismiss]}]
      [:section.card {:aria-labelledby "new-key-title"}
       [:h2#new-key-title {:tab-index -1 :ref req/focus-ref} "Your new key “" (:name created) "”"]
       [:p [:strong "Copy it now. It is shown only this once."]
        " Treat it like a password: whoever has it can use your account through the API."]
       [:code.secret {:ref #(reset! element %)} (:key created)]
       [:div.row.actions
        [:button {:on-click #(-> (copy! (:key created))
                                 (.then (fn [] (reset! copied :yes)))
                                 (.catch (fn [_] (select-text! @element) (reset! copied :no))))}
         "Copy key"]
        [:button.secondary {:on-click on-dismiss} "I have saved it"]]
       [:p.small {:role "status"}
        (case @copied
          :yes "Copied to the clipboard."
          :no "Copying didn't work here. The key is selected: copy it with your keyboard or the menu."
          "")]])))

(defn- create-form
  [_]
  (let [form (r/atom {:name "" :access nil})
        state (r/atom {})]
    (fn [{:keys [on-created]}]
      (let [{:keys [busy error]} @state]
        [:form.card {:on-submit
                     (fn [e]
                       (.preventDefault e)
                       (when-not (:busy @state)
                         (reset! state {:busy true})
                         (-> (req/checked
                              (api/request :post "/api/me/keys"
                                           {:json {:name (str/trim (:name @form))
                                                   :scopes (get-in access-levels [(:access @form) :scopes])}}))
                             (.then on-created)
                             (.catch (fn [e] (reset! state {:error (req/error-text e)}))))))}
         [:h2 "Create a key"]
         [:label "Name" [:input {:required true :max-length 100 :placeholder "e.g. My WordPress shop"
                                 :on-change #(swap! form assoc :name (.. % -target -value))}]]
         [:fieldset.choice.stacked
          [:legend "Access"]
          (for [k [:store :read]
                :let [{:keys [label hint]} (access-levels k)]]
            ^{:key k}
            [:label [:input {:type "radio" :name "access" :required true :default-checked (= k (:access @form))
                             :on-change #(swap! form assoc :access k)}]
             [:span label [:span.hint hint]]])]
         [req/error-banner error]
         [:button {:disabled busy} (if busy "Creating…" "Create key")]]))))

(defn- key-entry
  [_]
  (let [state (r/atom {})]
    (fn [{:keys [entry on-revoked]}]
      (let [{:keys [id name scopes created-at last-used-at]} entry
            {:keys [confirming kept busy error]} @state
            day (fn [iso] (subs iso 0 10))]
        [:li
         [:div.row.between
          [:div.key-name [:strong name] " · " (access-label scopes)
           [:div.small "Created " (day created-at) " · "
            (if last-used-at (str "last used " (day last-used-at)) "never used")]]
          (when-not confirming
            [:button.secondary {:on-click #(reset! state {:confirming true})
                                :ref (when kept req/focus-ref)
                                :aria-label (str "Revoke " name)}
             "Revoke"])]
         (when confirming
           [:div.banner.warn {:role "group" :aria-label (str "Revoke " name "?")}
            [:strong "Revoke “" name "”?"] " Programs that use it lose access at once. This can't be undone."
            [:div.row.actions
             [:button.danger {:ref req/focus-ref :disabled busy
                              :on-click (fn []
                                          (swap! state assoc :busy true :error nil)
                                          (-> (req/checked (api/request :delete (str "/api/me/keys/" (js/encodeURIComponent id))))
                                              (.then #(on-revoked entry))
                                              (.catch (fn [e] (reset! state {:confirming true :error (req/error-text e)})))))}
              (if busy "Revoking…" "Revoke key")]
             [:button.secondary {:on-click #(reset! state {:kept true}) :disabled busy} "Keep it"]]
            (when error [:p {:role "alert"} error])])]))))

(defn page
  "nav: navigation of the account pages. on-signed-out: called when the session has expired."
  [{:keys [on-signed-out]}]
  (let [state (r/atom {:loading true})
        load! (fn []
                (-> (req/checked (api/request :get "/api/me/keys"))
                    (.then (fn [body] (swap! state assoc :loading false :error nil :keys (:keys body))))
                    (.catch (fn [e]
                              (if (req/signed-out? e)
                                (on-signed-out)
                                (swap! state assoc :loading false :error (req/error-text e)))))))]
    (load!)
    (fn [{:keys [nav]}]
      (let [{:keys [loading error created revoked] entries :keys} @state]
        [:main
         nav
         [:h1 "API keys"]
         [:p.lead "A key lets another program, such as your WordPress shop, use your account without signing in."]
         (when revoked
           [:div.banner.ok {:role "status" :tab-index -1 :ref req/focus-ref} [:strong "Revoked."] " " revoked " no longer works."])
         (if created
           [new-key {:created created :on-dismiss #(swap! state dissoc :created)}]
           [create-form {:on-created (fn [body] (swap! state assoc :created body :revoked nil) (load!))}])
         [:h2 "Your keys"]
         (when error
           [:div.banner.warn {:role "alert"} error " "
            [:button.plain {:type "button" :on-click load!} "Try again"]])
         (cond loading [:p "Loading…"]
               (seq entries) [:ul.works
                              (for [entry entries]
                                ^{:key (:id entry)}
                                [key-entry {:entry entry
                                            :on-revoked (fn [{:keys [name]}]
                                                          (swap! state assoc :revoked name)
                                                          (load!))}])]
               (not error) [:p "No keys yet."])]))))
