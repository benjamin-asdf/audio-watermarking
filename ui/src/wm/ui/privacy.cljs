(ns wm.ui.privacy
  "Privacy page. A draft: what the code stores and sends, plus open points for the operator. Change it
  together with the code (wm.uploads, wm.jobs, schema.sql).")

(defn- open-point [text] [:mark "[To be filled in: " text "]"])

(defn page
  []
  [:main.privacy
   [:h1 "Privacy"]
   [:div.banner.warn [:strong "Draft."] " This page describes what the software does today. "
    "It is not finished, and the marked places still have to be filled in."]

   [:h2 "Who runs this"]
   [:p [open-point "name, address and contact of the operator"]]

   [:h2 "Your audio"]
   [:ul
    [:li [:strong "Desktop app: "] "marking, looking up a file and checking a YouTube video happen on your computer. "
     "The audio is not sent to us. The app sends the IDs it read and a fingerprint, a list of numbers "
     "calculated from the sound."]
    [:li [:strong "Looking up a file on this website: "] "the file is uploaded, read and deleted before you get the answer."]
    [:li [:strong "Marking a track on this website: "] "the track is uploaded and marked. The upload and the marked copy "
     "are deleted as soon as the marked copy has been sent back to you."]
    [:li [:strong "Marking through another program, such as a shop: "] "the upload waits in a queue on our server. "
     "It is deleted when marking ends, or after 24 hours if it was still waiting. The marked copy and the "
     "preview stay until the program deletes them, at most about 24 hours after marking."]
    [:li [:strong "Tag suggestions, if a shop asks for them: "] "the track is uploaded once more, waits in the same queue and "
     "is deleted as soon as it has been analysed."]]

   [:h2 "What we store"]
   [:ul
    [:li [:strong "Account: "] "your email address, when the account was created, and your plan. Sign-in links, "
     "sessions and API keys are stored only as hashes, API keys also with their name and last use. "
     "A session has no end date today; signing out removes it from your browser only."]
    [:li [:strong "Registered tracks: "] "the record you enter with all its earlier versions, the ID, a fingerprint and "
     "the SHA-256 checksum of the marked file, and the proofs of date."]
    [:li [:strong "Tag suggestions: "] "genre, mood, instruments, tempo and key that were suggested for a track, for as long as the "
     "track is registered. Only its owner can see them."]
    [:li [:strong "Your own licences: "] "their terms and documents, until you delete them. A licence used by a track or a sale can't be deleted."]
    [:li [:strong "Sales with purchase IDs: "] "the ID of the copy, the track, the licence, the time, whether it was revoked, and a "
     "buyer ID the shop chooses. Shops are meant to send a random one: we don't ask for the buyer's name or email. "
     "Only the seller can see the buyer ID here."]
    [:li [:strong "YouTube checks: "] "the video's ID, when it was checked, which earmark IDs were found in it and which "
     "account reported them. Everyone can ask for the result; it doesn't show who reported it. Links you only look up are not stored."]
    [:li [:strong "Server log: "] "the email address a sign-in link was sent to, and the address of a request that failed. "
     [open-point "how long this log and the web servers' access logs, which can contain IP addresses, are kept"]]]

   [:h2 "What is public"]
   [:p "The record of a registered track, including the contact you enter, its registration date, its proofs of date and its licence with "
    "the document. Anyone can look them up. Earlier versions of the record can be downloaded too."]
   [:p "Whoever has a copy that was sold with its own purchase ID can look up that ID, the licence it was sold under and whether it "
    "was revoked. They don't learn who bought it."]

   [:h2 "What others receive"]
   [:ul
    [:li "For the proofs of date we send a checksum of the record, not the record itself, to a timestamp service (DigiCert, "
     "or FreeTSA if it doesn't answer) and to the public OpenTimestamps servers."]
    [:li "Sign-in mails are sent by our own mail server to your mail provider."]
    [:li [open-point "hosting companies and the countries of the servers"]]]

   [:h2 "Backups"]
   [:p "The database is backed up every night, encrypted, and backups are deleted after 30 days. Uploaded audio is not in them."]

   [:h2 "Your browser"]
   [:p "While you are signed in, your browser keeps the session in its local storage. We set no cookies and load nothing from other sites."]

   [:h2 "Deleting your data"]
   [:p "There is no button yet to delete a registered track or an account. "
    [open-point "how to ask for it, and what happens to IDs already hidden in released files"]]
   [:p [open-point "legal basis, rights of the people concerned, and the authority for complaints"]]])
