# Satellite integration setup

This procedure applies to MoonCrater 1.55 on an RPM or Git installation. Start with the
[RHEL 10 installation guide](../setup/rhel10/README.md) or the [Apache and PostgreSQL guide](INSTALL.md).
The examples assume the application is installed in `/opt/mooncrater` and PHP runs as `apache`.

## 1. Import an inventory and assign display roles

Sign in as an administrator and open **Satellite Inventory Management**. Use **Upload Inventory CSV**
for a Satellite or External file. The same page provides filtered CSV downloads. For automatic
delivery and import, follow the [scheduled Satellite feed setup](../setup/satellite/README.md).

After the Satellite hosts are in the inventory, open **Settings → Satellite & Capsules**. Enter
the Satellite hostname and each Capsule hostname on its own line. These roles drive the dashboard
and protect infrastructure records in the cleaning flow. API and SSH endpoints are set separately.

## 2. Enable live Hammer prechecks

Install the root-owned `mooncrater-hammer-readonly` wrapper on Satellite and configure its Hammer
identity for the correct organization. Add the web account's public key with the forced command
documented in [Onboarding precheck with Hammer](../setup/satellite/README.md#onboarding-precheck-with-hammer).

On MoonCrater, set the Satellite SSH hostname and username in
`/etc/mooncrater/onboarding-hammer.json` using the [example profile](../setup/rhel10/onboarding-hammer.json.example).
Install the Apache-readable private key as `/etc/mooncrater/onboarding_ssh_key` with mode `0600` and
the verified Satellite host key in `/etc/mooncrater/onboarding_known_hosts`. Run the read-only
test in the Hammer guide and check that **Validate Inventory** identifies Hammer as the source.

## 3. Enable real registration and cleaning

1. Create a dedicated system user and group named `mooncrater-onboard`, with home
   `/var/lib/mooncrater-onboarding` and a non-login shell. Grant it directory traversal and read
   access to the protected database configuration, Hammer SSH profile and pinned host keys.
   Provision a separate worker-owned Hammer key and authorize only the read-only wrapper on
   Satellite. Set `MOONCRATER_HAMMER_KEY` in the root-managed
   `/etc/mooncrater/onboarding-worker.env` to the worker key path. Set `NO_PROXY` and `no_proxy`
   there when Satellite must be reached directly from a proxied installation.
2. Install Ansible, `sshpass`, Python 3 and PyYAML. As the worker user, install the pinned collection
   from `onboarding/ansible-requirements.yml`. Create `/etc/mooncrater/onboarding-ansible.cfg` with
   the worker collection path. For example, set `collections_path = /var/lib/mooncrater-onboarding/.ansible/collections`
   in its `[defaults]` section.
3. Use a protected editor or secret management to create `/etc/mooncrater/onboarding-registration.yml`.
   Set mode `0640` with owner `root` and group `mooncrater-onboard`. Configure these keys:

   | Key | Purpose |
   | --- | --- |
   | `satellite_host` | HTTPS URL of the Satellite API |
   | `satellite_user`, `satellite_password` | API service credentials |
   | `satellite_organization` | Organization name as returned by Satellite |
   | `satellite_location` | Default registration location, usually `PROD` |
   | `capsule.PROD`, `capsule.NPE` | Smart Proxy names for each location |
   | `hp0_activation_key` | Activation key for HP0 hosts outside the TF rules, if used |

   Trust the Satellite API CA on the controller. Grant registration and Host Collection access in
   the configured organization. Cleaning also requires permission to view and delete hosts and
   to list Smart Proxies. The cleaning API uses a direct HTTPS connection with certificate validation.
4. Configure HTTPS for the portal and provision the [credential encryption keys](SATELLITE_ONBOARDING.md#target-credential-encryption).
   The standard deployment requires HTTPS to submit target SSH credentials. A root-owned
   `/etc/mooncrater/onboarding-allow-http` marker explicitly permits HTTP and sends those form
   credentials without TLS. Registration uses password-only SSH on targets, with SSH host-key
   verification disabled and insecure Satellite bootstrap. Review this behavior before enabling it.
5. Test the Hammer precheck with both identities. Install and start the worker after verifying
   these prerequisites:

   ```bash
   cd /opt/mooncrater
   sudo php bin/migrate.php --apache-env
   sudo -u mooncrater-onboard env ANSIBLE_CONFIG=/etc/mooncrater/onboarding-ansible.cfg ansible-playbook --syntax-check -i localhost, onboarding/register.yml
   sudo install -m 0644 setup/systemd/mooncrater-onboarding-registration.{service,timer} /etc/systemd/system/
   sudo install -o root -g root -m 0644 /dev/null /etc/mooncrater/onboarding-registration.enabled
   sudo systemctl daemon-reload
   sudo systemctl enable --now mooncrater-onboarding-registration.timer
   sudo systemctl list-timers mooncrater-onboarding-registration.timer
   ```

Start with a single approved target in **Satellite Server Onboarding**. Registration removes
regular files directly under `/etc/yum.repos.d/` and forces registration. The job detail shows
each host's outcome even in **Quiet mode**. In **Satellite Server Cleaning**, a removal must
pass a fresh Satellite check. Verified removals appear in the **Removal Log** and stale local
records are removed from the current inventory.

## 4. Enable remote CSV management

With the exporter running on Satellite, install the 1.55
[`mooncrater-request-export` wrapper](../setup/satellite/README.md#on-demand-inventory-export).
The forced command uses a separate key and the same SSH hostname and username as the Hammer
profile. The account must own the configured exporter and be authorized to start system services.
Set an absolute exporter path in `/etc/mooncrater-satellite-export-trigger.conf`.

Verify the wrapper with `mooncrater-export-ready` using the export key. The portal lists finalized,
timestamped CSVs and imports the selected file. Older exports become historical snapshots.
The wrapper and bundled script share a daily limit and prevent concurrent export runs.

Use **Compare with Satellite** in the **Live Satellite Diff** section of **Satellite Inventory Management**
to compare current Satellite hostnames with the MoonCrater inventory through the read-only Hammer connection. The comparison
shows the last CSV snapshot and separates exact matches, differences and possible aliases.
Administrators can synchronize selected Satellite-only hosts after a fresh Hammer check. Existing
inventory records and possible aliases require separate review.

## 5. Verify the setup

- Confirm the dashboard shows the configured Satellite and Capsules.
- Run a real Hammer precheck and an onboarding simulation.
- Check the worker status with `journalctl -u mooncrater-onboarding-registration.service`.
- Review the CSV list and its import status in **Satellite Inventory Management**.
- Check exporter progress on Satellite with `journalctl -u mooncrater-satellite-export-request.service`.
## Nightly inventory pull

MoonCrater can use the configured Satellite export SSH wrapper to request one
daily export and import the finalized CSV directly. Install
`mooncrater-satellite-nightly.service` and `mooncrater-satellite-nightly.timer`
from `setup/systemd/`. For a source installation, set the service's
`ExecStart` to the active source tree. Run
`php bin/process-satellite-nightly.php --check` as the service account to
verify database access and the SSH wrapper, then reload systemd and enable
`mooncrater-satellite-nightly.timer`.

The timer runs at 02:00 in the server's timezone. It waits up to 30 minutes for
the current day's CSV, reuses any export already finalized that day, and
preserves a newer inventory snapshot. The last run appears in **Satellite
Inventory Management**, with service details in
`journalctl -u mooncrater-satellite-nightly.service`.
