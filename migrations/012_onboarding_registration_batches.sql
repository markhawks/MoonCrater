ALTER TABLE onboarding_simulations
    ADD COLUMN registration_group UUID,
    ADD COLUMN batch_number SMALLINT,
    ADD COLUMN credentials_released BOOLEAN NOT NULL DEFAULT FALSE,
    ADD CONSTRAINT onboarding_registration_batch_fields CHECK (
        (registration_group IS NULL AND batch_number IS NULL)
        OR (mode = 'registration' AND registration_group IS NOT NULL AND batch_number BETWEEN 1 AND 5 AND batch_number IS NOT NULL)
    ),
    ADD CONSTRAINT onboarding_registration_batch_unique UNIQUE (registration_group, batch_number);
