-- Initial schema for Todo application (PostgreSQL 18, UTF-8, UTC timestamps)

CREATE TABLE IF NOT EXISTS users (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    username text NOT NULL UNIQUE,
    password_hash text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS sessions (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id bigint NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash text NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    last_used_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL,
    user_agent text NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS lists (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id bigint NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name text NOT NULL,
    position double precision NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    deleted_at timestamptz NULL
);

CREATE TABLE IF NOT EXISTS tasks (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    list_id bigint NOT NULL REFERENCES lists(id) ON DELETE CASCADE,
    title text NOT NULL,
    note text NOT NULL DEFAULT '',
    done boolean NOT NULL DEFAULT false,
    done_at timestamptz NULL,
    due_date date NULL,
    position double precision NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    deleted_at timestamptz NULL
);

CREATE TABLE IF NOT EXISTS login_attempts (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ip text NOT NULL,
    username text NOT NULL,
    attempted_at timestamptz NOT NULL DEFAULT now(),
    success boolean NOT NULL DEFAULT false
);

-- Use Slovak ICU collation for list names and task titles when available in PostgreSQL
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_collation WHERE collname = 'sk-SK-x-icu') THEN
        ALTER TABLE lists ALTER COLUMN name TYPE text COLLATE "sk-SK-x-icu";
        ALTER TABLE tasks ALTER COLUMN title TYPE text COLLATE "sk-SK-x-icu";
    END IF;
END
$$;

-- Indexes (sessions.token_hash already has a unique index from UNIQUE constraint)
CREATE INDEX IF NOT EXISTS idx_tasks_list_position ON tasks (list_id, position);
CREATE INDEX IF NOT EXISTS idx_lists_user_position ON lists (user_id, position);
CREATE INDEX IF NOT EXISTS idx_sessions_user_id ON sessions (user_id);
CREATE INDEX IF NOT EXISTS idx_sessions_expires_at ON sessions (expires_at);
CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_attempted_at ON login_attempts (ip, attempted_at);
CREATE INDEX IF NOT EXISTS idx_login_attempts_username_attempted_at ON login_attempts (username, attempted_at);
