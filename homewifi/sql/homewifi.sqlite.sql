-- Same schema as homewifi.mysql.sql, SQLite dialect (sandbox / tests only).
PRAGMA journal_mode = WAL;

CREATE TABLE IF NOT EXISTS hw_plans (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  sku TEXT NOT NULL UNIQUE,
  kind TEXT NOT NULL DEFAULT 'hours',
  hours REAL NOT NULL,
  validity_days INTEGER NOT NULL,
  price INTEGER NOT NULL,
  label_en TEXT NOT NULL DEFAULT '',
  label_sw TEXT NOT NULL DEFAULT '',
  sort INTEGER NOT NULL DEFAULT 0,
  enabled INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS hw_orders (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ref TEXT NOT NULL UNIQUE,
  plan_sku TEXT NOT NULL,
  price INTEGER NOT NULL,
  devices INTEGER NOT NULL DEFAULT 1,
  mac TEXT NOT NULL DEFAULT '',
  phone TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'pending',
  provider TEXT NOT NULL DEFAULT 'malipopay',
  provider_txn_id TEXT NOT NULL DEFAULT '',
  created_at INTEGER NOT NULL,
  prompt_expires_at INTEGER NOT NULL,
  paid_at INTEGER
);

CREATE TABLE IF NOT EXISTS hw_payments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  order_ref TEXT NOT NULL,
  provider TEXT NOT NULL,
  provider_txn_id TEXT NOT NULL,
  amount INTEGER NOT NULL,
  currency TEXT NOT NULL DEFAULT 'TZS',
  late INTEGER NOT NULL DEFAULT 0,
  received_at INTEGER NOT NULL,
  raw TEXT,
  UNIQUE (provider, provider_txn_id)
);

CREATE TABLE IF NOT EXISTS hw_sessions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  order_ref TEXT NOT NULL,
  plan_sku TEXT NOT NULL,
  mac TEXT NOT NULL,
  extra_devices INTEGER NOT NULL DEFAULT 0,
  granted_seconds INTEGER NOT NULL,
  connected_seconds INTEGER NOT NULL DEFAULT 0,
  started_at INTEGER,
  last_seen INTEGER,
  hard_expires_at INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'waiting_login',
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS hw_session_devices (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  session_id INTEGER NOT NULL,
  mac TEXT NOT NULL,
  surcharge INTEGER NOT NULL DEFAULT 0,
  UNIQUE (session_id, mac)
);

CREATE TABLE IF NOT EXISTS hw_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ts INTEGER NOT NULL,
  kind TEXT NOT NULL,
  ref TEXT NOT NULL DEFAULT '',
  detail TEXT NOT NULL DEFAULT ''
);
