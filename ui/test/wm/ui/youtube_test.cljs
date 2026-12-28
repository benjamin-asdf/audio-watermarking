(ns wm.ui.youtube-test
  (:require [clojure.string :as str]
            [clojure.test :refer [deftest is testing]]
            [wm.ui.csv :as csv]
            [wm.ui.youtube :as youtube]))

(deftest cells-cannot-become-formulas
  (doseq [[in out] {"=1+1" "\"'=1+1\""
                    "+49 1" "\"'+49 1\""
                    "-okMarked01" "\"'-okMarked01\""
                    "@SUM(A1)" "\"'@SUM(A1)\""
                    "  =1" "\"'  =1\""
                    "\t=1" "\"' =1\""
                    "\"=1" "\"'\"\"=1\""
                    "＝1+1" "\"'＝1+1\""
                    "a;=1" "\"a;'=1\""
                    "a; \"@x" "\"a;' \"\"@x\""
                    "x\r\n=1" "\"x =1\""}]
    (is (= out (csv/cell in)) (pr-str in)))
  (testing "ordinary text stays as it is"
    (is (= "\"Rock-n-Roll; a = b, \"\"live\"\"\"" (csv/cell "Rock-n-Roll; a = b, \"live\"")))
    (is (= "\"\"" (csv/cell nil)))
    (is (= "\"2\"" (csv/cell 2)))))

(deftest tables
  (is (= "﻿\"a\",\"b\"\r\n\"1\",\"\"\r\n" (csv/table [["a" :a] ["b" :b]] [{:a 1}]))))

(deftest links-from-pasted-text
  (is (= ["https://youtu.be/a" "b"] (youtube/split-links " https://youtu.be/a,\n\nb\thttps://youtu.be/a ")))
  (is (= [] (youtube/split-links " \n"))))

(deftest one-row-per-video
  (is (= [{:video-id "a" :url 1} {:video-id "b" :url 3} {:video-id nil :url "x"} {:video-id nil :url "y"}]
         (youtube/distinct-videos [{:video-id "a" :url 1} {:video-id "a" :url 2} {:video-id "b" :url 3}
                                   {:video-id nil :url "x"} {:video-id nil :url "y"}]))))

(deftest what-can-be-checked
  (is (youtube/checkable? {:status "unknown"}))
  (is (youtube/checkable? {:status "no-mark" :step :failed}))
  (is (not (youtube/checkable? {:status "unknown" :step :queued})))
  (is (not (youtube/checkable? {:status "detected"})))
  (is (not (youtube/checkable? {:status "invalid-url"}))))

(deftest nothing-is-called-free
  (doseq [status ["unknown" "no-mark"]]
    (is (str/includes? (youtube/status-text status) "does not mean the music is free to use"))))

(deftest several-offered-licences
  (let [m {:licence nil :licences [{:name "Creator"} {:name "Commercial"}]}]
    (is (str/includes? (youtube/licence-state m) "which one they bought"))
    (is (str/includes? (youtube/csv-text [{:url "u" :status "detected" :matches [m]}]) "Creator, Commercial"))
    (is (str/includes? (youtube/licence-state {:licence nil :licences []}) "No licence on record"))))

(deftest only-web-links
  (is (= "https://a.b/c" (youtube/web-link "https://a.b/c")))
  (is (nil? (youtube/web-link "javascript:alert(1)")))
  (is (nil? (youtube/web-link nil))))

(deftest licence-warnings
  (is (= "Licence revoked" (youtube/licence-state {:revoked true :licence {:kind "preset"}})))
  (is (= "No licence on record. Ask the artist." (youtube/licence-state {})))
  (is (= "Custom licence, not reviewed by earmark" (youtube/licence-state {:licence {:kind "custom"}})))
  (is (= "Draft licence text" (youtube/licence-state {:licence {:kind "preset" :reviewed false}}))))

(deftest credit-lines
  (is (= "Music: {title} – Song" (youtube/credit-line {:artist "{title}" :title "Song"
                                                       :licence {:fields {:credit-text "Music: {artist} – {title}"}}})))
  (is (nil? (youtube/credit-line {:licence nil}))))
