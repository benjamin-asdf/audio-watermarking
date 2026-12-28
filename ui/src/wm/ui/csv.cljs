(ns wm.ui.csv
  "CSV that is safe to open in a spreadsheet: titles, artists and licence names come from other
  people, and a cell starting with = + - @ would run as a formula."
  (:require [clojure.string :as str]))

(def ^:private formula-start
  "Also the full-width forms, which some spreadsheets treat alike."
  "[=+\\-@＝＋－＠]")

(def ^:private control-characters
  ;; As a string: in a regex literal the compiler would put raw line separators into the script.
  (js/RegExp. "[\\u0000-\\u001F\\u007F\\u2028\\u2029]+" "g"))

(defn cell
  "Quoted cell. A leading ' marks text in spreadsheets. Programs that split at ; instead of , see
  new cells inside the text, so those starts are guarded as well."
  [x]
  (let [s (-> (str x)
              (str/replace control-characters " ")
              (str/replace (js/RegExp. (str "^(?=[\\s\"']*" formula-start ")") "g") "'")
              (str/replace (js/RegExp. (str ";(?=[\\s\"']*" formula-start ")") "g") ";'"))]
    (str "\"" (str/replace s "\"" "\"\"") "\"")))

(defn table
  "columns: [[header row-fn] ...]. With a byte order mark, so Excel reads it as UTF-8."
  [columns rows]
  (let [line (fn [cells] (str (str/join "," (map cell cells)) "\r\n"))]
    (apply str "﻿"
           (line (map first columns))
           (for [row rows] (line (for [[_ f] columns] (f row)))))))
