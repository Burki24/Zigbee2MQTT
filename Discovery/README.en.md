[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT Discovery

Discovery finds Zigbee2MQTT installations through MQTT brokers and offers their [Configurators](../Configurator/README.en.md). It belongs to the [Zigbee2MQTT library](../README.en.md).

## Requirements and installation

- Symcon 9.1 or newer.
- A running [Zigbee2MQTT](https://www.zigbee2mqtt.io) instance for automatic discovery. Use the setup wizard to prepare a fresh installation.
- An MQTT broker: either a Symcon MQTT Server or an external broker such as Mosquitto.

Create Discovery after installing the library from the Module Store. Discovery itself needs no initial configuration. For an already configured Symcon MQTT Client or Server, it searches through that existing connection. You can also enter an external broker manually.

## Discovering installations

The form immediately displays the most recently cached results. If the cache is older than 60 seconds, a background search examines the MQTT Clients and Servers configured in Symcon and updates the form. **Refresh discovery** starts a search manually.

![Discovery overview](imgs/config1.png)
![Discovery configuration](imgs/config2.png)

**Gateway** shows the associated Symcon instance and identifies **MQTT 3.1.1** and **MQTT 5** clients. A current MQTT 5 Client from the Mosquitto library supplies online states through its existing connection. One of its subscriptions must cover `<base topic>/bridge/state`, for example `zigbee2mqtt/#` or `+/bridge/state`. Creating a Configurator from a discovered entry uses the gateway type shown in that row. Older gateways and direct broker searches still use MQTT 3.1.1.

Select a result and choose **Create**. Symcon creates the matching Configurator and, when required for a manually entered external broker, an MQTT Client and Client Socket. Creation requires your use of the normal configurator controls. **Configure** opens the existing Configurator for the next setup steps.

## Setting up Zigbee2MQTT with Docker

Open **Set up Zigbee2MQTT** in Discovery and select **Docker**. Enter the MQTT broker URL as reachable from the container, a single-level base topic such as `zigbee2mqtt`, and any MQTT credentials Zigbee2MQTT needs. Select the coordinator's adapter type. Supply either a USB device path on the Linux Docker host, preferably `/dev/serial/by-id/...`, or the network coordinator's address, such as `tcp://coordinator:6638`.

Both installation methods default to MQTT 3.1.1. If your broker supports MQTT 5, select **Use MQTT 5 for Zigbee2MQTT** to include `mqtt.version: 5` in the exported `data/configuration.yaml`. Configure the Symcon gateway separately.

Download `zigbee2mqtt-docker.zip` and extract it into a new folder on the Docker host. It contains `compose.yaml` and `data/configuration.yaml`. If you entered credentials, it also contains `data/secret.yaml` with the credentials in plain text. Keep the ZIP and this file private. The wizard does not save these credentials in Symcon.

Run `docker compose up -d` in the new folder. Zigbee2MQTT reads the completed configuration at startup. Its frontend is accessible at `http://127.0.0.1:8080` on the Docker host. Once Zigbee2MQTT is online, refresh Discovery and create the matching Configurator.

## Installing Zigbee2MQTT natively with systemd

In **Set up Zigbee2MQTT**, choose **Native with systemd (Debian or Ubuntu)**. The installer requires a Debian or Ubuntu host with systemd running, a 64-bit CPU (amd64 or arm64), Internet access for installation, and a reachable MQTT broker. Enter the broker address, base topic, optional credentials, and USB or network coordinator.

Extract `zigbee2mqtt-native.zip` on the Linux host and run `sudo bash install.sh` in the extracted directory. The installer sets up Zigbee2MQTT 2.14.3 with a dedicated Node.js runtime in `/opt/zigbee2mqtt` and enables `zigbee2mqtt.service` at boot. It protects existing installations at the destination paths. Zigbee2MQTT runs as the `zigbee2mqtt` system user and keeps configuration and runtime data in `/var/lib/zigbee2mqtt`. If you entered MQTT credentials, the ZIP includes `data/secret.yaml`, which is installed as `/var/lib/zigbee2mqtt/secret.yaml`. Keep the ZIP private.

The frontend is accessible locally on the Linux host at `http://127.0.0.1:8080`. Use `systemctl status zigbee2mqtt` to check the service and `journalctl -u zigbee2mqtt -n 50` to diagnose startup failures. Once Zigbee2MQTT is online, refresh Discovery.

For Stable updates and switching between Stable and Dev from [Bridge maintenance](../Bridge/README.en.md), run `sudo bash enable-updates.sh` from the extracted native ZIP on the Linux host. If the maintenance listener is already installed, rerun the command from the current ZIP. It prints the maintenance key for Symcon and reuses any existing key.

## Manually specifying an external broker

Enter the broker URL and, if needed, username and password. Empty credentials are appropriate only if the broker permits anonymous access.

| URL scheme | Connection |
| --- | --- |
| `mqtt://` | Unencrypted MQTT. |
| `mqtts://` | MQTT over TLS. Certificate and hostname verification are enabled by default. |

For TLS, the server certificate must be trusted by the Symcon system and valid for the specified host. For explicitly trusted local brokers with self-signed certificates, **Verify TLS certificate** and **Verify TLS hostname** can be disabled deliberately. This retains encryption but no longer fully verifies the broker's identity. Do this only on a trusted local network with a broker you control.

Discovery never automatically falls back from a failed TLS connection to unencrypted MQTT. These verification options affect only Discovery's direct search of external brokers. Existing Zigbee2MQTT instances continue communicating through their configured Symcon MQTT splitter.

## Reusing an existing configurator

When moving an installation to another MQTT connection, **Reuse existing configurator (optional)** lets you explicitly select an existing configurator with the same base topic, including a disconnected configurator. Its configuration is offered for the chosen target. Selecting a candidate alone does not change a connection; you must deliberately apply the proposed configuration. Where several source or target connections exist, choose the intended combination explicitly.

Configurators already connected to the matching broker remain associated with that connection. Identical base topics on different MQTT connections are not sufficient grounds to merge installations automatically.

## Variables, functions and actions

Discovery creates no status variables and has no public PHP commands or external user actions. Search, manual broker entry and configurator selection are performed through the configuration form.

## Further information

- [Library installation and migration](../README.en.md)
- [Configurator](../Configurator/README.en.md)
- [Changelog](../CHANGELOG.en.md)
- [Beta release notes](../docs/BETA_RELEASE_NOTES.md#english)
- [License: CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)

The module is free for non-commercial use. Optional support: [PayPal](https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW) or the [author's wishlist](https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share).
