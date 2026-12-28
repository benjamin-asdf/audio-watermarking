CREATE TABLE IF NOT EXISTS accounts (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  email text NOT NULL UNIQUE,
  created_at timestamptz NOT NULL DEFAULT now()
);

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
