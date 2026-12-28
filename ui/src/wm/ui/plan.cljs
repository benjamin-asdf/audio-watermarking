(ns wm.ui.plan
  "Plan and usage on the account pages. No prices and nothing to buy here."
  (:require [clojure.string :as str]
            [reagent.core :as r]
            [wm.ui.api :as api]
            [wm.ui.request :as req]))

(defn- usage-text
  [{:keys [plan enforced works purchase-ids]}]
  (let [{:keys [used limit]} works]
    [:<> [:strong (str/capitalize plan) " plan"] " · " used " of " limit " marked tracks · purchase IDs "
     (if purchase-ids "included" "not included")
     (cond (not enforced) ". These limits are not switched on: nothing is refused."
           (<= limit used) ". You can't register more tracks. The ones you have stay registered.")]))

(defn usage
  "One line; nothing while loading or if the server does not answer (an older one has no plans)."
  []
  (let [state (r/atom nil)]
    (-> (req/checked (api/request :get "/api/me/plan"))
        (.then #(reset! state %))
        (.catch (fn [_])))
    (fn []
      (when-let [plan @state] [:p.small.plan [usage-text plan]]))))
