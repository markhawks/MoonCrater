INSERT INTO app_settings (setting_key, setting_value)
SELECT 'onboarding_custom_host_collections', jsonb_object_agg(name, true)::text
FROM (
    SELECT DISTINCT targets -> 0 ->> 'host_collection' AS name
    FROM onboarding_simulations
    WHERE mode = 'registration' AND NULLIF(targets -> 0 ->> 'host_collection', '') IS NOT NULL
) AS previous
HAVING count(*) > 0
ON CONFLICT (setting_key) DO UPDATE
SET setting_value = (app_settings.setting_value::jsonb || EXCLUDED.setting_value::jsonb)::text,
    updated_at = CURRENT_TIMESTAMP;
