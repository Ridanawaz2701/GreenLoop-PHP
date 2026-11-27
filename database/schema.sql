-- GreenLoop schema (SQLite). Safe to run more than once.
CREATE TABLE IF NOT EXISTS materials (
  code         TEXT PRIMARY KEY,
  label        TEXT NOT NULL,
  rate_per_kg  INTEGER NOT NULL CHECK (rate_per_kg > 0)
);

CREATE TABLE IF NOT EXISTS slots (
  id           INTEGER PRIMARY KEY,
  zone         TEXT NOT NULL,
  day          TEXT NOT NULL,
  time_range   TEXT NOT NULL,
  capacity     INTEGER NOT NULL CHECK (capacity > 0),
  base_booked  INTEGER NOT NULL DEFAULT 0 CHECK (base_booked >= 0),
  max_kg       INTEGER NOT NULL CHECK (max_kg > 0)
);

CREATE TABLE IF NOT EXISTS slot_materials (
  slot_id   INTEGER NOT NULL REFERENCES slots(id) ON DELETE CASCADE,
  material  TEXT    NOT NULL REFERENCES materials(code),
  PRIMARY KEY (slot_id, material)
);

CREATE TABLE IF NOT EXISTS pickup_requests (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_token TEXT    NOT NULL,            -- random id kept in the PHP session
  name        TEXT    NOT NULL,
  phone       TEXT    NOT NULL,            -- stored as 03XXXXXXXXX
  address     TEXT    NOT NULL,
  slot_id     INTEGER NOT NULL REFERENCES slots(id),
  weight      REAL    NOT NULL CHECK (weight >= 1 AND weight <= 200),
  credit      INTEGER NOT NULL,
  notes       TEXT    NOT NULL DEFAULT '',
  created_at  TEXT    NOT NULL DEFAULT (datetime('now')),
  updated_at  TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_requests_owner ON pickup_requests(owner_token);
CREATE INDEX IF NOT EXISTS idx_requests_slot  ON pickup_requests(slot_id);

CREATE TABLE IF NOT EXISTS request_materials (
  request_id INTEGER NOT NULL REFERENCES pickup_requests(id) ON DELETE CASCADE,
  material   TEXT    NOT NULL REFERENCES materials(code),
  PRIMARY KEY (request_id, material)
);
