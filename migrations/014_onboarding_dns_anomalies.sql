CREATE TABLE onboarding_dns_anomalies (
    hostname TEXT PRIMARY KEY,
    status TEXT NOT NULL CHECK (status IN ('review', 'blocked', 'resolved')),
    reason TEXT NOT NULL,
    details JSONB NOT NULL,
    first_checked_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp(),
    last_checked_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp()
);
