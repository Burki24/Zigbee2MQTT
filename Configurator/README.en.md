[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT Configurator

The configurator reads Zigbee2MQTT devices and groups and lets you create the corresponding Symcon instances. It is part of the [Zigbee2MQTT library](../README.en.md).

## Requirements and installation

- Symcon 9.1 or newer.
- A running [Zigbee2MQTT](https://www.zigbee2mqtt.io) installation and an MQTT broker, either Symcon's MQTT Server or an external broker such as Mosquitto.
- A configurator connected to the matching Symcon MQTT Client or MQTT Server and configured with the installation's MQTT base topic.
- A matching [Bridge instance](../Bridge/README.en.md) and the Symcon extension installed in Zigbee2MQTT. Install or update the extension manually from the Bridge.

Create the configurator through [Discovery](../Discovery/README.en.md), then apply its configuration. An MQTT configurator for generic MQTT devices is not required.

## Configuration and everyday use

**Ambiguous MQTT names.** The configurator lists affected Zigbee2MQTT devices and groups and locally configured topics on the same connection and base topic. Zigbee2MQTT can route `Room/request/set` to `Room` instead of `Room/request`. Avoid the suffix `/request` and the path segments `/set` and `/get`. Names such as `Room/request/Lamp`, `Room/Request` and `request` remain valid.

The configurator shows both names in a collision. For example, `Room/request`, `Room/response` and `Room/availability` overlap with topics used by `Room`. The [Bridge](../Bridge/README.en.md) checks both directions, including device and group pairs. The suffixes `/response` and `/availability` are valid if there is no corresponding conflict.

Matching prioritizes IEEE addresses and group IDs. A replacement using the previous name cannot take over an instance bound to a different identity. Instances without a configured identifier can still match by topic. After a rename, check the existing instance before creating another one.

On refresh the configurator first checks `bridge/request/options`. After a successful reply it requests `getDevicesLight` and `getGroups` separately from the Symcon Extension as needed. Each request has its own 5-second timeout. Only replies on the expected topic count. Retained replies and replies with a different ID cannot complete a request. Legacy replies without an ID follow the [Bridge matching rules](../Bridge/README.en.md#mqtt-confirmations-and-timeouts).

Classic commands and scenes for existing names ending in `/request` require the matching Bridge to have received both `online` and a stable Zigbee2MQTT version through 2.14.4 without the retain flag in the [current connection](../Bridge/README.en.md#command-session). After a disconnect, both reports are required again. On `2.14.4-dev`, 2.15.0 or an unknown version, these classic paths remain blocked. [Device requests](../Device/README.en.md#confirmed-device-commands) remain available after a successful probe. Groups have no such path. Embedded `/get` or `/set` segments remain blocked.

The module never renames anything automatically. If needed, rename affected devices or groups manually in Zigbee2MQTT, refresh the lists and check the topic of the existing Symcon instance, scripts and external MQTT subscriptions.

![Configurator](imgs/configurator.png)

| Control | Meaning |
| --- | --- |
| MQTT Base Topic | The base topic used by this Zigbee2MQTT installation. Different installations on the same broker need different base topics. |
| Devices | Devices and existing matching [Device instances](../Device/README.en.md). |
| Groups | Groups and existing matching [Group instances](../Group/README.en.md). |
| Configure gateway | Opens the connected MQTT Client or Server. |
| Change gateway | Selects another MQTT splitter. Check that it belongs to the intended Zigbee2MQTT installation. |
| Create new instances in | The starting Symcon category for new instances. |
| Topic | The Zigbee2MQTT friendly name/topic, optionally containing a hierarchy separated by `/`. |
| Name | The last topic segment for a new instance, or the existing Symcon instance's name. |
| Create / Configure | Creates selected missing instances, or opens an existing instance. |

The Devices list is initially expanded; Groups is initially collapsed. Technical columns such as network address, description and power source are hidden by default. The screenshot shows both lists expanded for explanation. The row colors follow the [standard Symcon configurator conventions](https://www.symcon.de/en/service/documentation/basics/instances/configurators/).

Below the base topic, the configurator shows the matching Bridge name and instance ID even when the gateway is inactive. If no Bridge or several Bridges match, check the gateway and base topic of the existing instances first. The configurator does not create Bridges.

Only create a separate Bridge in the Symcon object tree if this network has none. Use the Bridge to install or update the Symcon extension. Then refresh the configurator lists.

### Topic hierarchy

Friendly names such as `Floor/Room/Lighting/Lamp` appear as a hierarchy. The configurator creates the necessary categories below the selected starting category when you create instances. Use unique names and avoid empty path segments or a trailing `/`.

![MQTT topic hierarchy](imgs/mqtt_struktur.png)

### Refreshing lists

The form immediately shows local instances and the latest data from the matching Bridge. It checks connectivity in the background and requests missing lists or lists older than 60 seconds from the extension. The status line indicates pending updates and missing responses.

The console's device search can trigger this check while the configurator is open. The configurator updates individual fields in place. Each table keeps its filter and scroll position when its entries and instance creation options are unchanged.

Choose **Refresh lists** to request both lists again, for example after renaming a device. Existing assignments remain visible if the installation is offline or data is stale. Creating instances from affected entries requires current data.

### Multiple Zigbee2MQTT installations

Instances are matched using both the connected MQTT splitter and the base topic. An instance on another splitter is never automatically adopted or changed. If the same physical device exists only as an instance on another connection, this configurator offers a separate instance on its own connection. Correct accidentally connected instances manually using normal Symcon configuration.

Existing device and group instances on this configurator's splitter and base topic remain listed even when Zigbee2MQTT returns an empty device list.

### Status messages

| Message or symptom | What to check |
| --- | --- |
| Instance has no active parent | Use Configure/Change gateway to select an active MQTT connection. |
| Zigbee2MQTT returned no device data | Check in the separate Bridge instance whether the Symcon extension is installed and up to date. |
| Zigbee2MQTT does not respond | Check the Zigbee2MQTT service, broker, connection and base topic. |
| An existing device/group appears as new | Check both the MQTT splitter and base topic of the existing instance. Different installations are intentionally isolated. |

## Variables, PHP functions and actions

The configurator creates no status variables and exposes no PHP functions intended for user scripts. Use its configuration form and the normal Symcon configurator controls. Form buttons such as Refresh are internal UI actions.

## Further information

- [Library installation and migration](../README.en.md)
- [Changelog](../CHANGELOG.en.md)
- [Beta release notes](../docs/BETA_RELEASE_NOTES.md#english)
- [License: CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)

The module is free for non-commercial use. Optional support: [PayPal](https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW) or the [author's wishlist](https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share).
