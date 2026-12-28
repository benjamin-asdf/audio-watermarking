(ns wm.ui.youtube
  "Which marked tracks are in these YouTube videos, and under which licence? The website shows
  stored results. The desktop app also checks the rest: it fetches the audio with the user's own
  yt-dlp, reads the mark locally and reports the candidates."
  (:require [clojure.string :as str]
            [reagent.core :as r]
            [wm.ui.api :as api]
            [wm.ui.csv :as csv]
            [wm.ui.platform :as platform]))

(def max-urls-per-call 100)

;; Global, so a running check survives a visit to another page (e.g. to sign in).
;; :rows is a vector of API entries plus our own keys:
;;   :step   nil | :queued | :working | :reporting | :failed | :cancelled
;;   :phase :percent   of the running step
;;   :error  text for :failed
;;   :found  local detection whose report did not get through; a retry sends it without a new fetch
(defonce state (r/atom {:text "" :rows []}))

;; ---------------------------------------------------------------------------
;; data

(defn split-links
  "Links from pasted text, separated by white space or commas, without repeats."
  [text]
  (vec (distinct (remove str/blank? (str/split text #"[\s,]+")))))

(defn distinct-videos
  "Different links to the same video become one row."
  [entries]
  (->> entries
       (reduce (fn [[seen out] {:keys [video-id url] :as e}]
                 (let [k (or video-id url)]
                   (if (seen k) [seen out] [(conj seen k) (conj out e)])))
               [#{} []])
       second))

(defn checkable?
  "Can be fetched: a real video without a stored track, not already under way."
  [{:keys [status step]}]
  (and (#{"unknown" "no-mark"} status) (not (#{:queued :working :reporting} step))))

(defn- counted
  [n noun]
  (str n " " noun (when (not= 1 n) "s")))

(def status-texts
  {"detected" "Track found"
   "no-mark" "No mark found. This does not mean the music is free to use."
   "unknown" "Not checked yet. This does not mean the music is free to use."
   "invalid-url" "Not a YouTube video link."})

(defn status-text
  [status]
  (get status-texts status (str "Unexpected answer: " status)))

(defn audio-text
  [audio]
  (case audio
    "verified" "matches the registered recording"
    "audio-differs" "the audio differs from the registered recording: a remix, a mix with speech, or a copied mark"
    "id-found" "mark found, recording not compared"
    nil))

(defn licence-state
  "What to know before relying on the licence."
  [{:keys [licence licences revoked]}]
  (cond
    revoked "Licence revoked"
    (and (nil? licence) (seq licences)) "Licences are sold for this track. Ask the uploader which one they bought."
    (nil? licence) "No licence on record. Ask the artist."
    (= "custom" (:kind licence)) "Custom licence, not reviewed by earmark"
    (not (:reviewed licence)) "Draft licence text"))

(defn- allowed [x] (case x true "allowed" false "not allowed" "not stated"))
(defn- yes-no [x] (case x true "yes" false "no" ""))

(defn web-link
  "url if it is a plain web address, else nil: the value comes from the server."
  [url]
  (when (and (string? url) (re-find #"^https?://" url)) url))

(defn credit-line
  "The credit text of the licence with this track's names filled in."
  [{:keys [artist title licence]}]
  (some-> (get-in licence [:fields :credit-text])
          (str/split #"(?=\{)|(?<=\})")
          (->> (map #(case % "{artist}" artist "{title}" title %))
               (apply str))))

(def csv-columns
  "Rows are [entry match]; match is nil unless a track was found."
  (let [entry (fn [k] (fn [[e _]] (get e k)))
        match (fn [& ks] (fn [[_ m]] (get-in m ks)))
        field (fn [k] (fn [[_ m]] (when (:licence m) (allowed (get-in m [:licence :fields k])))))]
    [["url" (entry :url)]
     ["video-id" (entry :video-id)]
     ["status" (entry :status)]
     ["note" (fn [[e _]] (status-text (:status e)))]
     ["error" (entry :error)]
     ["checked-at" (entry :checked-at)]
     ["title" (match :title)]
     ["artist" (match :artist)]
     ;; Spreadsheets round such long numbers; the page address keeps the ID intact.
     ["track-page" (fn [[_ m]] (some->> (:work-id m) (str "/w/") api/public-url))]
     ["work-id" (match :work-id)]
     ["earmark-id" (match :earmark-id)]
     ["audio" (match :audio)]
     ["licence" (match :licence :name)]
     ["licence-id" (match :licence :id)]
     ["licence-version" (match :licence :version)]
     ["offered-licences" (fn [[_ m]] (str/join ", " (map :name (:licences m))))]
     ["licence-note" (fn [[_ m]] (when m (licence-state m)))]
     ["youtube" (field :youtube)]
     ["monetization" (field :monetization)]
     ["advertising" (field :advertising)]
     ["credit-required" (fn [[_ m]] (yes-no (get-in m [:licence :fields :credit])))]
     ["credit-text" (fn [[_ m]] (credit-line m))]
     ["term-months" (fn [[_ m]] (when-let [l (:licence m)] (or (get-in l [:fields :term-months]) "unlimited")))]
     ["revoked" (fn [[_ m]] (yes-no (:revoked m)))]
     ["licence-document" (match :licence :document-url)]
     ["reported-by" (match :reported-by)]]))

(defn csv-text
  [entries]
  (csv/table csv-columns
             (for [e entries
                   m (or (seq (:matches e)) [nil])]
               [e m])))

;; ---------------------------------------------------------------------------
;; the queue: one video at a time

(defn- row-of
  [video-id]
  (first (filter #(= video-id (:video-id %)) (:rows @state))))

(defn- update-row!
  [video-id f & args]
  (swap! state update :rows
         (fn [rows] (mapv #(if (= video-id (:video-id %)) (apply f % args) %) rows))))

(defn- fail-row!
  [video-id message]
  (update-row! video-id assoc :step :failed :error message))

(defn- requeue-rest!
  "Puts everything still queued back to `step`."
  [step]
  (swap! state update :rows (fn [rows] (mapv #(if (= :queued (:step %)) (assoc % :step step) %) rows))))

(defn- report!
  "Sends the local result. The row keeps it until the server has taken it."
  [{:keys [video-id url]} {:keys [candidates fingerprint] :as found}]
  (update-row! video-id assoc :step :reporting :found found)
  (-> (api/report-video url candidates fingerprint)
      (.then (fn [{:keys [status body]}]
               (case status
                 200 (update-row! video-id #(-> (merge % (dissoc body :url)) (dissoc :step :error :found)))
                 401 (do (api/set-session! nil)
                         (requeue-rest! nil)
                         (fail-row! video-id "Your sign-in expired. Sign in again, then retry."))
                 (fail-row! video-id (str "Checked, but the result could not be saved: "
                                          (or (:error body) (str "server error " status)))))))
      (.catch (fn [_] (fail-row! video-id "Checked, but the server could not be reached.")))))

(defn- check!
  [{:keys [video-id found] :as row}]
  (if found
    (report! row found)
    (let [job (js/Date.now)]
      (swap! state assoc :job job)
      (update-row! video-id assoc :step :working :phase "fetching" :percent nil)
      (.then (platform/invoke "youtube_check" {:videoId video-id :job job})
             (fn [report] (report! row (js->clj report :keywordize-keys true)))
             (fn [e]
               (let [{:keys [kind message]} (js->clj e :keywordize-keys true)]
                 (if (= "cancelled" kind)
                   (update-row! video-id assoc :step :cancelled)
                   (fail-row! video-id (or message (str e))))))))))

(defn- run-queue!
  []
  (if-let [row (first (filter #(= :queued (:step %)) (:rows @state)))]
    (do (swap! state assoc :running? true)
        (.then (check! row) run-queue!))
    (swap! state dissoc :running? :job)))

(defn- enqueue!
  "Starts the queue, or adds to the running one."
  [video-ids]
  (let [ids (set video-ids)]
    (swap! state update :rows
           (fn [rows] (mapv #(if (ids (:video-id %)) (-> % (assoc :step :queued) (dissoc :error)) %) rows)))
    (when-not (:running? @state) (run-queue!))))

(defn- cancel!
  []
  (requeue-rest! :cancelled)
  (when-let [job (:job @state)]
    (platform/invoke "youtube_cancel" {:job job})))

;; ---------------------------------------------------------------------------
;; setup: sign-in, yt-dlp, consent

(defn ready?
  [{:keys [tool]}]
  (boolean (and (platform/desktop?) (api/session) (:tool tool) (:consent tool))))

(defn- set-tool!
  "Runs a setup command; its answer is the status of yt-dlp and the consent."
  [command]
  (swap! state assoc :tool-busy? true :tool-error nil)
  (-> (platform/invoke command {})
      (.then (fn [s] (swap! state assoc :tool (js->clj s :keywordize-keys true))))
      (.catch (fn [e] (swap! state assoc :tool-error (str e))))
      (.then (fn [_] (swap! state dissoc :tool-busy?)))))

(defn- checkable-ids
  [rows]
  (map :video-id (filter checkable? rows)))

(defn- start-if-ready!
  []
  (when (ready? @state) (enqueue! (checkable-ids (:rows @state)))))

(defn- accept-notice!
  []
  (-> (platform/invoke "youtube_consent" {})
      (.then (fn [_]
               (swap! state assoc-in [:tool :consent] true)
               (start-if-ready!)))
      (.catch (fn [e] (swap! state assoc :tool-error (str e))))))

(defn- resolve-all
  "Promise of the entries for all links, asked for in portions."
  [links]
  (reduce (fn [p urls]
            (.then p (fn [entries]
                       (.then (api/resolve-videos urls)
                              (fn [{:keys [status body]}]
                                (if (= 200 status)
                                  (into entries (:results body))
                                  (throw (js/Error. (or (:error body) (str "Server error " status))))))))))
          (js/Promise.resolve [])
          (partition-all max-urls-per-call links)))

(defn- look-up!
  []
  (let [links (split-links (:text @state))]
    (when (seq links)
      (swap! state assoc :resolving? true :error nil :exported nil)
      (-> (resolve-all links)
          (.then (fn [entries]
                   (swap! state assoc :rows (distinct-videos entries))
                   (start-if-ready!)))
          (.catch (fn [e] (swap! state assoc :error (str "Could not look up the links: " (or (.-message e) e)))))
          (.then (fn [_] (swap! state dissoc :resolving?)))))))

(defn- save-in-browser!
  [text]
  (let [url (js/URL.createObjectURL (js/Blob. #js [text] #js {:type "text/csv;charset=utf-8"}))]
    (.click (doto (js/document.createElement "a") (aset "href" url) (aset "download" "earmark-youtube.csv")))
    (js/setTimeout #(js/URL.revokeObjectURL url) 60000)))

(defn- export!
  []
  (let [text (csv-text (:rows @state))]
    (swap! state assoc :exported nil :error nil)
    (if (platform/desktop?)
      (-> (platform/invoke "youtube_save_csv" {:csv text})
          (.then (fn [path] (when path (swap! state assoc :exported path))))
          (.catch (fn [e] (swap! state assoc :error (str e)))))
      (save-in-browser! text))))

;; ---------------------------------------------------------------------------
;; view

(defn- external
  [url & children]
  (into [:a {:href url :target "_blank" :rel "noopener noreferrer"}] children))

(defn- install-help
  [os]
  [:div
   [:p "To check videos, the app uses " [:strong "yt-dlp"] ", a free program that you install yourself. "
    "It was not found on this computer."]
   [:ul
    (case os
      "macos" [:li "With Homebrew: " [:code "brew install yt-dlp"]]
      "windows" [:li "In a terminal: " [:code "winget install yt-dlp.yt-dlp"]]
      [:li "With your package manager, or " [:code "pipx install yt-dlp"]
       " for a newer version than many distributions ship"])
    [:li "Or download it: " [external "https://github.com/yt-dlp/yt-dlp/wiki/Installation" "installation guide"]]]])

(defn- tool-panel
  [{:keys [tool tool-busy? tool-error]}]
  (let [{:keys [problem os]} tool]
    [:div.card.yt-setup
     (if tool
       [install-help os]
       [:p "Looking for yt-dlp…"])
     (when problem [:div.banner.warn problem])
     (when tool-error [:div.banner.warn tool-error])
     [:div.row
      [:button {:disabled tool-busy? :on-click #(set-tool! "youtube_status")} (if tool-busy? "Looking…" "Look again")]
      [:button {:disabled tool-busy? :on-click #(set-tool! "youtube_pick_tool")} "Choose the program…"]]]))

(defn- notice-panel
  []
  [:div.card.yt-notice
   [:h2 "Before the first check"]
   [:p "To read the mark, the app has to fetch the audio of each video to your computer. "
    [:strong "YouTube's terms forbid downloads without permission"]
    " from YouTube or the rights holders. You decide which videos you check, and you are responsible for that."]
   [:p.small "The app fetches one video at a time with your yt-dlp, without any login, and deletes the audio "
    "right after reading it. The audio never reaches us; we get the video link, the mark candidates and a "
    "fingerprint of the sound."]
   [:button.big {:on-click accept-notice!} "I understand, continue"]])

(defn- setup-panel
  "The next thing that is missing before videos can be checked, or nil."
  [link {:keys [tool] :as s}]
  (cond
    (not (:tool tool)) [tool-panel s]
    (not (:consent tool)) [notice-panel]
    (not (api/session)) [:div.banner.yt-signin "Please " [link "/login" "sign in"]
                         " to check videos: results are stored with the account that reports them. "
                         "Your list stays here."]))

(defn- licence-view
  [{:keys [licence licences] :as match}]
  (let [{:keys [name version fields document-url]} licence
        {:keys [youtube monetization advertising credit term-months]} fields]
    [:<>
     [:dt "Licence"]
     [:dd
      (when licence
        [:div (if-let [url (web-link document-url)] [external url name] name) " " [:span.small "version " version]])
      (when (and (nil? licence) (seq licences))
        [:div "Offered: " (str/join ", " (map :name licences))])
      (when-let [t (licence-state match)] [:div [:span.tag.warn t]])
      (when licence
        [:div.small "YouTube " (allowed youtube) " · monetization " (allowed monetization)
         " · advertising " (allowed advertising)
         " · credit " (if credit "required" "not required")
         (when term-months (str " · " (counted term-months "month")))])
      (when-let [c (and credit (credit-line match))] [:div.small "Credit: " c])]]))

(defn- match-view
  [link {:keys [artist title work-id audio reported-by] :as match} checked-at]
  [:div.yt-match
   [:div [link (str "/w/" work-id) [:strong title]] " · " artist]
   [:dl
    [licence-view match]
    [:dt "Audio"] [:dd (audio-text audio)]
    (when reported-by
      [:<> [:dt "Reported"] [:dd (if (= "desktop-app" reported-by) "by a user of the desktop app" (str "by " reported-by))
                             (when checked-at (str ", " (subs checked-at 0 10)))]])]])

(defn- step-text
  [{:keys [step phase percent]}]
  (case step
    :queued "Waiting"
    :working (str (if (= "listening" phase) "Listening for a mark" "Fetching the audio") (when percent (str ", " percent " %")) "…")
    :reporting "Saving the result…"
    :cancelled "Cancelled"
    nil))

(defn- row-view
  [link can-check? {:keys [url video-id status matches checked-at step error] :as row}]
  (let [idle? (not (#{:queued :working :reporting} step))]
    [:li {:class (str "yt-" status) :data-video video-id}
     [:div.row.between
      [:code.path (if video-id [external (str "https://www.youtube.com/watch?v=" video-id) url] url)]
      (when (and can-check? idle? video-id)
        [:button.minor {:on-click #(enqueue! [video-id])}
         (cond (= :failed step) "Retry"
               (or (= "unknown" status) (= :cancelled step)) "Check"
               :else "Check again")])]
     (when-let [t (step-text row)] [:div.yt-step t])
     (when (= :failed step) [:div.banner.warn error])
     (when (and idle? (not= :failed step))
       [:div {:class (if (= "detected" status) "yt-found" "small")} (status-text status)])
     (for [[i m] (map-indexed vector matches)]
       ^{:key i} [match-view link m checked-at])]))

(defn- summary
  [rows]
  (let [n (frequencies (map :status rows))]
    (str (counted (count rows) "video") ": "
         (str/join ", " (for [[k label] [["detected" "with a track"] ["no-mark" "without a mark"]
                                         ["unknown" "not checked"] ["invalid-url" "not a video link"]]
                              :when (n k)]
                          (str (n k) " " label))))))

(defn- list-actions
  [{:keys [rows running? exported] :as s}]
  (let [failed (map :video-id (filter #(= :failed (:step %)) rows))
        others (remove (set failed) (checkable-ids rows))]
    [:<>
     [:p.yt-summary {:role "status"} (summary rows)]
     [:div.row
      (when running? [:button {:on-click cancel!} "Cancel"])
      (when (and (ready? s) (not running?) (seq others))
        [:button.yt-check {:on-click #(enqueue! others)} "Check " (counted (count others) "video")])
      (when (and (ready? s) (seq failed))
        [:button.yt-retry {:on-click #(enqueue! failed)} "Retry " (count failed) " failed"])
      [:button.minor.yt-export {:on-click export!} "Export as CSV"]]
     (when exported [:div.banner.ok "Saved: " [:code exported]])]))

(defn page
  [_]
  (r/with-let [_ (when (platform/desktop?) (set-tool! "youtube_status"))
               unlisten (when (platform/desktop?)
                          (.listen (.-event (platform/tauri)) "youtube-progress"
                                   (fn [^js e]
                                     (let [{:keys [job progress]} (js->clj (.-payload e) :keywordize-keys true)]
                                       (when (= job (:job @state))
                                         (swap! state update :rows
                                                (fn [rows] (mapv #(if (= :working (:step %)) (merge % progress) %) rows))))))))]
    (let [{:keys [link desktop-app-url]} (r/props (r/current-component))
          {:keys [rows resolving? running? error text] :as s} @state
          desktop? (platform/desktop?)
          setup (when desktop? (setup-panel link s))]
      [:main.youtube
       [:h1 "Which music is in these videos?"]
       [:p.lead "Paste YouTube links. If a video contains marked music, you see the track, the artist and the licence."]
       [:form {:on-submit (fn [e] (.preventDefault e) (look-up!))}
        [:label "YouTube links, one per line"
         ;; Uncontrolled, see record-form in wm.ui.core.
         [:textarea {:default-value text :rows 5 :placeholder "https://www.youtube.com/watch?v=…"
                     :disabled running?
                     :on-change #(swap! state assoc :text (.. % -target -value))}]]
        [:button.big {:disabled (or resolving? running?)} (if resolving? "Looking up…" "Check links")]]
       (when error [:div.banner.warn error])
       setup
       (when-not desktop?
         [:p.small "This page shows results that were already reported. To check other videos, use the "
          [external desktop-app-url "desktop app"] " for Linux, macOS and Windows: it reads the mark on your computer."])
       (when (seq rows)
         [:section
          [list-actions s]
          [:ul.works
           (for [[i row] (map-indexed vector rows)]
             ^{:key (or (:video-id row) i)} [row-view link (ready? s) row])]
          [:p.small "A result is a report by a user, not a legal check. A video without a found mark can still "
           "contain protected music."]])])
    (finally (some-> ^js unlisten (.then (fn [f] (f)))))))
