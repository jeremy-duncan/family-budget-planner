-- Family Budget Planner schema (PostgreSQL 18)
-- All money values are numeric(12,2). Amounts per pay period are stored as numeric[]
-- so a budget can have any number of pay periods per month (default: 1st Pay, 2nd Pay).

BEGIN;

CREATE TABLE IF NOT EXISTS app_user (
    id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    username      text NOT NULL UNIQUE CHECK (username ~ '^[A-Za-z0-9._-]{3,64}$'),
    password_hash text NOT NULL,
    display_name  text NOT NULL DEFAULT '',
    created_at    timestamptz NOT NULL DEFAULT now(),
    last_login    timestamptz
);

-- Upgrades for databases created by earlier versions (safe to re-run).
ALTER TABLE app_user ADD COLUMN IF NOT EXISTS failed_logins integer NOT NULL DEFAULT 0;
ALTER TABLE app_user ADD COLUMN IF NOT EXISTS locked_until timestamptz;

CREATE TABLE IF NOT EXISTS budget (
    id             bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    owner_id       bigint NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
    name           text NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
    period_labels  text[] NOT NULL DEFAULT ARRAY['1st Pay','2nd Pay'],
    start_month    date NOT NULL DEFAULT date_trunc('month', now())::date,
    notes          text NOT NULL DEFAULT '',
    created_at     timestamptz NOT NULL DEFAULT now(),
    updated_at     timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS budget_owner_idx ON budget(owner_id);

CREATE TABLE IF NOT EXISTS category (
    id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    budget_id  bigint NOT NULL REFERENCES budget(id) ON DELETE CASCADE,
    name       text NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
    kind       text NOT NULL CHECK (kind IN ('income','expense')),
    sort_order integer NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS category_budget_idx ON category(budget_id);

CREATE TABLE IF NOT EXISTS line_item (
    id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    category_id       bigint NOT NULL REFERENCES category(id) ON DELETE CASCADE,
    name              text NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
    amounts           numeric(12,2)[] NOT NULL DEFAULT '{}',
    -- Months of the projection this item stays active (e.g. "DONE IN 3 MOS" = 3). NULL = ongoing.
    ends_after_months integer CHECK (ends_after_months IS NULL OR ends_after_months BETWEEN 1 AND 600),
    note              text NOT NULL DEFAULT '',
    sort_order        integer NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS line_item_category_idx ON line_item(category_id);

CREATE TABLE IF NOT EXISTS scenario (
    id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    budget_id       bigint NOT NULL REFERENCES budget(id) ON DELETE CASCADE,
    name            text NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
    description     text NOT NULL DEFAULT '',
    horizon_months  integer NOT NULL DEFAULT 24 CHECK (horizon_months BETWEEN 1 AND 360),
    starting_balance numeric(14,2) NOT NULL DEFAULT 0,
    created_at      timestamptz NOT NULL DEFAULT now(),
    updated_at      timestamptz NOT NULL DEFAULT now(),
    UNIQUE (budget_id, name)
);
CREATE INDEX IF NOT EXISTS scenario_budget_idx ON scenario(budget_id);

-- One "what-if" rule inside a scenario.
--   target: all_income | all_expense | category | item | new_item
--   mode:   percent (+/- % of base), delta (+/- $ per month), set ($ per month),
--           growth (annual % compounding monthly from start_month)
CREATE TABLE IF NOT EXISTS scenario_adjustment (
    id           bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    scenario_id  bigint NOT NULL REFERENCES scenario(id) ON DELETE CASCADE,
    target       text NOT NULL CHECK (target IN ('all_income','all_expense','category','item','new_item')),
    target_id    bigint,
    new_name     text NOT NULL DEFAULT '',
    new_kind     text CHECK (new_kind IS NULL OR new_kind IN ('income','expense')),
    mode         text NOT NULL CHECK (mode IN ('percent','delta','set','growth')),
    value        numeric(12,4) NOT NULL,
    start_month  integer NOT NULL DEFAULT 1 CHECK (start_month >= 1),
    end_month    integer CHECK (end_month IS NULL OR end_month >= start_month),
    sort_order   integer NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS scenario_adj_scenario_idx ON scenario_adjustment(scenario_id);

COMMIT;
