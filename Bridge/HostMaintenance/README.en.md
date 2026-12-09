# Native Zigbee2MQTT host maintenance

[Deutsch](README.md)

The maintenance service runs alongside Zigbee2MQTT on a Linux host with systemd. Symcon reaches it through the MQTT broker configured for the corresponding Bridge. Each managed host uses its own MQTT base topic and maintenance key.

## Setup

For guided setup, open **Bridge → Advanced administration → Zigbee2MQTT maintenance → Set up maintenance**. Select **Native Linux / Debian LXC (systemd)** or **Docker Compose** and open the console of the system running Zigbee2MQTT.

- **One-time HTTPS command:** Enter the Symcon HTTPS address reachable from the Zigbee2MQTT host, such as `https://symcon.example:3777`. Select **Generate one-time HTTPS command**, paste the entire command into the console and press Enter. The download requires `curl` and a certificate trusted by the host. It works once and expires after five minutes. Generate a new command if the transfer is interrupted.
- **Paste block without HTTPS:** Select **Generate paste block for setup without HTTPS**. In the console, run `bash --noprofile --norc +o history` so the pairing key in the block stays out of command history. Paste the entire block into this shell and press Enter. Use `exit` to leave the shell after setup.
- **Download as a file:** Copy `symcon-z2m-setup.sh` to the system running Zigbee2MQTT and run `bash ./symcon-z2m-setup.sh`.

The installer uses the selected Bridge's base topic and reads or requests the MQTT credentials on that system.

- **Systemd:** The installer uses administrator permission to set up the existing maintenance service and prompts for any settings it cannot detect. One native installation per host can currently be managed this way.
- **Docker Compose:** The installer finds running Zigbee2MQTT Compose services matching the base topic and starts a companion container on the existing application networks. The Bridge provides host status and Zigbee2MQTT data backup. Docker Compose manages container images and restores.
- **Debian LXC on Proxmox:** Open the console of the container running Zigbee2MQTT and run the installer there. It also detects standard Proxmox Community Scripts installations under `/opt/zigbee2mqtt`. If the service runs as `root`, the installer asks for confirmation, creates a dedicated service account and restarts Zigbee2MQTT under that account. Zigbee2MQTT must be running before the change. The installer then waits for a new MQTT online message. On failure it restores the original installation and service configuration and starts the old service. The installer temporarily needs disk space for a copy of the application and its data. A USB coordinator passed into the container must be accessible to the new account through the `dialout` group.

The Bridge puts its pairing key in the installer. After setup, select **Next** under **Connect and verify**. Symcon saves the key after a valid signed response. Both commands remove their temporary file automatically. Delete any manually downloaded copy after setup. If this Bridge is already paired or you have already run its installer, select **The maintenance service is already installed** to skip to verification. When connecting an older service to a new Bridge, the installer asks for confirmation before replacing the previous pairing.

### Native setup with an existing configuration file

1. On the Zigbee2MQTT host, run `systemctl show -p User -p WorkingDirectory zigbee2mqtt.service` to find the service user and application directory. Zigbee2MQTT must run as an unprivileged user. The parents of the application directory and of a separate data directory must be under root control.
2. Copy `Bridge/HostMaintenance` to the Zigbee2MQTT host. Copy `config.example.json` to a private local file and set the service name, application and data directories, MQTT base topic, and broker connection. Native installations typically use a `data` subdirectory or the path set through `ZIGBEE2MQTT_DATA`. Set `nodeBinDirectory` to the directory containing Node.js and Corepack for the build. Keep it outside the managed application and data directories.
3. On the host, run `sudo bash install.sh /path/to/maintenance-config.json` from the copied directory. The host needs system-wide Node.js 22 or later and npm for the maintenance listener, plus Git, Python 3, Corepack, and the build prerequisites of the target Zigbee2MQTT release.
4. In the corresponding Symcon Bridge, open **Advanced administration → Zigbee2MQTT maintenance → Native Linux host maintenance** and select **Check Zigbee2MQTT host**. Enter the key generated on that host and select **Check host status**. The version and service status appear in the open dialog. Repeat setup separately for each Pi.

For Dev updates, upgrade the Symcon module library and the maintenance service on the Zigbee2MQTT host. Run `sudo bash install.sh /etc/symcon-z2m-maintenance/config.json` from the current `Bridge/HostMaintenance` directory on the host. The installer reuses the existing maintenance key.

Select **Remember the maintenance key for this Bridge** to save the key after a verified response. Leave the key field empty for later status checks. The update, channel switch, and restore wizards indicate when they use the saved key. Select **Next** to proceed. Symcon uses the key for the matching MQTT gateway and base topic. The Bridge stores it as a Symcon attribute, and backups can contain it in plain text. Select **Forget saved maintenance key** to remove it from the Bridge.

Set `version: 3` for MQTT 3.1.1 or `version: 5` for MQTT 5. Use `mqtts://` for TLS. The MQTT configuration can specify `ca`, `cert`, and `key` files. Relative paths resolve inside `/etc/symcon-z2m-maintenance`, and the service user needs read access to these files. The maintenance service's MQTT credentials stay on its host.

When using broker ACLs, the listener needs read access to `<base topic>/bridge/info`, `<base topic>/bridge/state`, and `<base topic>/bridge/symcon-native-update/request/+`, and write access to `<base topic>/bridge/symcon-native-update/response/+`. Symcon needs write access to the request topics and read access to the responses. The hosts use synchronised clocks to identify expired requests.

## Maintenance

- **Stable update** checks the latest official Stable release. If startup fails, the host restores the existing local build and its data.
- **Check for a native Dev update or switch to Dev** finds the latest Dev commit for a running Stable or Dev installation. When switching from Stable to Dev, the host saves the Stable application and its data. A Dev update preserves any saved Stable installation for later restoration.
- **If a Dev update fails to start**, the host restores the immediately preceding local Dev build and its data. The worker takes this snapshot before switching. It also works for an existing Dev installation without a Stable snapshot.
- **Restore Stable** restores the saved application and data and keeps a separate snapshot of the Dev data.

The Bridge shows the base topic and target before each operation. The host builds the candidate before stopping Zigbee2MQTT. It reports success after fresh MQTT messages confirm that the expected version is online. For Dev, the worker also verifies the confirmed commit. A file switch interrupted partway is rolled back at the start of the next maintenance operation. Remote maintenance requires a reachable host and broker.

Snapshots are stored in `.<application directory name>-symcon-maintenance` alongside the application. Provide space for another installation and a copy of the data. Setting up the maintenance service leaves the running Zigbee2MQTT process in place. Check `journalctl -u symcon-z2m-maintenance.service -u 'symcon-z2m-worker@*'` for status and errors. [Official Linux installation guide](https://www.zigbee2mqtt.io/guide/installation/01_linux.html)

## Update the maintenance service from the Bridge

Use the current installer on the Linux host once to enable service updates. On an existing host, run `sudo bash install.sh /etc/symcon-z2m-maintenance/config.json`. The installer reuses the saved configuration and maintenance key.

Select **Check for a maintenance service update**. The Bridge displays the commit from `Burki24/Zigbee2MQTT` on `Symcon-9.1_MQTT5` for confirmation. The worker verifies the bundle, installs the dependencies from the lockfile, and restarts the maintenance service. Zigbee2MQTT keeps running during the update.

The result appears below the button. **Green** means the new service started and subscribed to its MQTT topics. If this fails, the worker starts the previous service version and reports the rollback. The result is stored on the host and delivered when the service connects to MQTT.
