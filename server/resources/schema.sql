CREATE TABLE IF NOT EXISTS accounts (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  email text NOT NULL UNIQUE,
  created_at timestamptz NOT NULL DEFAULT now()
);

-- What the account may use, see wm.plans. Changed with wm.admin only.
ALTER TABLE accounts ADD COLUMN IF NOT EXISTS plan text NOT NULL DEFAULT 'free' CHECK (plan IN ('free', 'pro'));

-- Magic-link tokens: single use, short lived. Only hashes are stored.
CREATE TABLE IF NOT EXISTS login_tokens (
  token_hash bytea PRIMARY KEY,
  account_id uuid NOT NULL REFERENCES accounts(id),
  expires_at timestamptz NOT NULL,
  used_at timestamptz
);

-- Desktop sign-in: the app holds a secret poll id (only its hash is stored) and claims a session
-- once the link was confirmed in the browser.
ALTER TABLE login_tokens ADD COLUMN IF NOT EXISTS poll_hash bytea UNIQUE;
ALTER TABLE login_tokens ADD COLUMN IF NOT EXISTS poll_claimed_at timestamptz;

CREATE TABLE IF NOT EXISTS sessions (
  token_hash bytea PRIMARY KEY,
  account_id uuid NOT NULL REFERENCES accounts(id),
  created_at timestamptz NOT NULL DEFAULT now()
);

-- One row per marked recording. id is the work-id hidden in the audio.
CREATE TABLE IF NOT EXISTS works (
  id bigint PRIMARY KEY,
  account_id uuid NOT NULL REFERENCES accounts(id),
  engine text NOT NULL,
  payload_hex text NOT NULL UNIQUE,
  status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'final')),
  fingerprint integer[],
  audio_sha256 text,
  created_at timestamptz NOT NULL DEFAULT now(),
  finalized_at timestamptz
);

CREATE INDEX IF NOT EXISTS works_by_account ON works (account_id);

-- Public record, versioned. Each version's canonical JSON is timestamped with OpenTimestamps.
CREATE TABLE IF NOT EXISTS work_versions (
  work_id bigint NOT NULL REFERENCES works(id),
  version integer NOT NULL,
  record jsonb NOT NULL,
  record_canonical bytea NOT NULL,
  record_sha256 text NOT NULL,
  ots bytea,
  ots_status text NOT NULL DEFAULT 'none' CHECK (ots_status IN ('none', 'pending', 'complete', 'failed')),
  created_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (work_id, version)
);

-- RFC 3161 timestamp per version, signed by a public TSA (wm.tsa), the proof shown first.
-- OpenTimestamps (ots above) stays as a second, long-term proof.
ALTER TABLE work_versions ADD COLUMN IF NOT EXISTS tsa_response bytea;
ALTER TABLE work_versions ADD COLUMN IF NOT EXISTS tsa_url text;
ALTER TABLE work_versions ADD COLUMN IF NOT EXISTS tsa_time timestamptz;

-- API keys (emk_...): only the SHA-256 is stored. Revoked keys keep their row, so it stays visible
-- in the database when a key was last used.
CREATE TABLE IF NOT EXISTS api_keys (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  account_id uuid NOT NULL REFERENCES accounts(id),
  name text NOT NULL,
  key_hash bytea NOT NULL UNIQUE,
  scopes text[] NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  last_used_at timestamptz,
  revoked_at timestamptz
);

-- Custom licences. Presets live in the code (wm.licences). Versions are only ever inserted.
CREATE TABLE IF NOT EXISTS licences (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  account_id uuid NOT NULL REFERENCES accounts(id),
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS licence_versions (
  licence_id uuid NOT NULL REFERENCES licences(id),
  version integer NOT NULL,
  name text NOT NULL,
  fields jsonb NOT NULL,
  document_type text NOT NULL CHECK (document_type IN ('text', 'pdf')),
  document bytea NOT NULL,
  document_sha256 text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (licence_id, version)
);

-- YouTube videos somebody checked with the desktop app, and the earmark IDs found in them.
-- An earmark ID is a work or purchase ID; everything else about it is read when resolving.
CREATE TABLE IF NOT EXISTS checked_videos (
  video_id text PRIMARY KEY,
  checked_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS video_matches (
  video_id text NOT NULL REFERENCES checked_videos(video_id),
  earmark_id bigint NOT NULL,
  audio text NOT NULL CHECK (audio IN ('verified', 'audio-differs', 'id-found')),
  reported_by uuid NOT NULL REFERENCES accounts(id),
  reported_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (video_id, earmark_id)
);

-- One ID space for everything an audio mark can carry (works, purchases). The trigger claims the ID
-- for every insert, whoever does it; if it is taken, the row is skipped, so
-- "INSERT ... ON CONFLICT DO NOTHING RETURNING id" returns nothing and the caller draws another ID.
CREATE TABLE IF NOT EXISTS earmark_ids (id bigint PRIMARY KEY);

-- (one line: wm.db/migrate! splits this file at semicolons that end a line)
CREATE OR REPLACE FUNCTION claim_earmark_id() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN INSERT INTO earmark_ids (id) VALUES (NEW.id) ON CONFLICT DO NOTHING; IF FOUND THEN RETURN NEW; END IF; RETURN NULL; END $$;

CREATE OR REPLACE TRIGGER works_claim_id BEFORE INSERT ON works
  FOR EACH ROW EXECUTE FUNCTION claim_earmark_id();

-- Works from before this table existed.
INSERT INTO earmark_ids (id) SELECT id FROM works ON CONFLICT DO NOTHING;

-- A buyer's own ID, hidden in their copy instead of the work's ID. buyer_id is opaque and private
-- to the shop: it never appears in a public answer.
CREATE TABLE IF NOT EXISTS purchases (
  id bigint PRIMARY KEY,
  work_id bigint NOT NULL REFERENCES works(id),
  buyer_id text NOT NULL,
  licence_id text NOT NULL,
  licence_version integer NOT NULL,
  engine text NOT NULL,
  payload_hex text NOT NULL UNIQUE,
  created_at timestamptz NOT NULL DEFAULT now(),
  revoked_at timestamptz,
  UNIQUE (work_id, buyer_id)
);

CREATE OR REPLACE TRIGGER purchases_claim_id BEFORE INSERT ON purchases
  FOR EACH ROW EXECUTE FUNCTION claim_earmark_id();

-- Marking queue (wm.jobs). The audio lies in WM_JOBS_DIR/<id>/. 'uploading' is internal: the row is
-- there before the files, so that concurrent uploads count towards the limit per account.
CREATE TABLE IF NOT EXISTS jobs (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  account_id uuid NOT NULL REFERENCES accounts(id),
  kind text NOT NULL,
  earmark_id bigint NOT NULL,
  format text NOT NULL,
  name text,
  preview boolean NOT NULL,
  status text NOT NULL DEFAULT 'uploading'
    CHECK (status IN ('uploading', 'queued', 'running', 'done', 'failed')),
  attempts integer NOT NULL DEFAULT 0,
  error text,
  duration double precision,
  peaks jsonb,
  created_at timestamptz NOT NULL DEFAULT now(),
  finished_at timestamptz
);

CREATE INDEX IF NOT EXISTS jobs_by_account ON jobs (account_id);

-- retry: the job failed for a temporary reason. plan_limit: the plan limit that made it fail.
-- registering: the work is being registered, so the owner cannot remove the marked file now.
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS retry boolean NOT NULL DEFAULT false;
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS plan_limit text;
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS registering boolean NOT NULL DEFAULT false;

-- 'analysis' (wm.analysis) came later; for it, earmark_id is the work's ID.
ALTER TABLE jobs DROP CONSTRAINT IF EXISTS jobs_kind_check;
ALTER TABLE jobs ADD CONSTRAINT jobs_kind_check CHECK (kind IN ('work', 'purchase', 'analysis'));
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS analysis jsonb;

-- Two uploads for one ID at the same time would put the same ID into different audio. An analysis
-- writes no ID, so it may run next to a marking job of the same work.
DROP INDEX IF EXISTS jobs_one_open_per_id;
CREATE UNIQUE INDEX IF NOT EXISTS jobs_one_open_per_id_and_use ON jobs (earmark_id, (kind = 'analysis'))
  WHERE status IN ('uploading', 'queued', 'running');

-- Latest suggestions per work: {"bpm", "key", "tags"}. Private to the owner, never part of the record.
CREATE TABLE IF NOT EXISTS work_analyses (
  work_id bigint PRIMARY KEY REFERENCES works(id),
  analysis jsonb NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now()
);
