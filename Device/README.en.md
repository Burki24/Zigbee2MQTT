[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT Device

Represents one Zigbee2MQTT device in Symcon. The instance derives variables, actions and native presentations from the device's exposes and received payloads. Supported devices can also use a combined HTML-SDK tile.

## Contents

- [Requirements and installation](#requirements-and-installation)
- [Configuration and first use](#configuration-and-first-use)
- [Visualization](#visualization)
- [Device maintenance and removal](#device-maintenance-and-removal)
- [Device options](#device-options)
- [Binding and reporting](#binding-and-reporting)
- [Variables and maintenance](#variables-and-maintenance)
- [Operational notes](#operational-notes)
- [PHP functions](#php-functions)
- [Actions and further information](#actions-and-further-information)

## Requirements and installation

- Symcon 9.1 or newer, a working Zigbee2MQTT installation and an internal or external MQTT broker.
- Install this module as part of the [Zigbee2MQTT library](../README.en.md), then create devices using the [Configurator](../Configurator/README.en.md).
- Install or update the Symcon extension manually from the matching [Bridge](../Bridge/README.en.md).

## Configuration and first use

When you create a device or change its gateway, base topic, device topic or IEEE address, the device checks its Bridge for a matching availability message. If the mapping is unambiguous, the device applies that state. If the state is unknown, the device waits for the next regular message. This check leaves deleted or disabled status variables untouched.

![Device configuration](imgs/config.png)

| Setting or area | Meaning |
| --- | --- |
| MQTT Base Topic | Base topic of this Zigbee2MQTT installation; normally supplied by the Configurator. |
| MQTT Topic | Device's `friendly_name`, initially usually its IEEE address. Renaming a device in Zigbee2MQTT changes its MQTT topic. Update the Symcon configuration manually or use the Configurator's topic correction. |
| IEEE address | Stable device identity independent of the friendly name. Do not change it casually. A deliberate one-for-one replacement with an equivalent device is a possible exception. |
| Device information | The form shows the model and Zigbee2MQTT documentation link even if the image is missing. **Refresh device information** retries missing downloads. The module caches validated PNG and WebP images by model under `user/IPSZigbee2MQTT/icons` and reads them when you open the form. Images may differ from the actual device. |
| Refresh device information | Reads exposes and device details again. A missing IEEE address discovered for an existing instance is suggested in the form only: check it, then use **Apply** to save. |
| Visualization | Displays the active combined tile and applicable options. |
| Advanced device settings | Less frequent regular tasks: maintenance, options, variables, binding and reporting. Only applicable sections are shown. |
| Expert tools | Advanced removal, stale-variable maintenance, debug export, IEEE editing and missing translations. The test center is a separate top-level area. |
| Gateway | The connected Symcon MQTT Client or MQTT Server. It must belong to the intended Zigbee2MQTT installation. |

After creation, check the IEEE address/topic/model, refresh the information if the Zigbee2MQTT definition changed, inspect **Variables**, and check the active visualization. Change device options, binding and reporting only when the intended behavior and device support are clear. Test commands through the corresponding variables or test center; battery devices may need waking.

If MQTT routing blocks the refresh, look for `LoadDeviceInfo` in the instance debug log. Check `MQTT-Versand` for rejected commands and `MQTT-Empfang` for discarded state and availability reports. If the bridge reports a different IEEE address, compare the instance's address and MQTT topic with the device in Zigbee2MQTT.

**Single and bulk updates.** Use **Update instances** on the bridge to add new device variables while keeping existing presentations. For new options or changed limits, select **Refresh device information** on the individual device. This can change the module default. Custom presentations, profiles and actions retain priority. Check the limits of any custom presentation.

**Numeric write limits.** After either refresh, commands use the latest device limits and step sizes even if a slider still shows the old range. The module checks values after conversion to device units. Steps start at the specified minimum or at zero if no minimum is given. Explicit device presets remain available. One invalid value cancels the entire command. Previously reported values are preserved. Review your automations when limits change.

For `Z2M_WriteValueInteger` and `Z2M_WriteValueFloat`, `true` only confirms that the action was invoked. To detect rejected values in a script, check for `false` from `Z2M_SendSetCommand` or the `invalid` status from `Z2M_RequestSet`.

**Type conflicts and lost write access.** If a field now requires a different Symcon type, its last value remains visible. The log identifies the variable by ident and ID. Check scripts, events and archived values before any manual migration. Reports resume when the type matches again. If only write access is lost, the variable still receives reports. The module suspends the previous default action and can restore it when the type and write access match again. Review custom scripts and raw MQTT commands separately. References to renamed properties remain attached to the old ID.

**Door lock access codes.** Select **Refresh device information** and reopen the form. **Access codes** appears for a verified lock that exposes a user slot and a text code together. Check the IEEE address and select PIN or RFID. Enter the slot and the code together. **Save or replace code** can overwrite an existing credential. Leading zeros are preserved.

- **Deleting a user** revokes access. Select **Delete user…**, enter the same slot again and select **Delete user permanently**. An empty code never triggers deletion. Check the result at the lock. The sent message confirms handoff to the MQTT client only.
- Existing variables retain their IDs. The module disables individual PIN and RFID actions. Review custom actions and scripts. On the owning device, submit a complete entry with e.g. `Z2M_SendSetCommand($id, ['pin_code' => ['user' => $slot, 'pin_code' => $pin]])` using an integer slot and a string PIN. Empty codes and partial commands are rejected.
- The module masks these commands in debug output. The MQTT broker and Zigbee2MQTT receive the credentials. Restrict MQTT access and keep credentials out of shared logs. Configure the integration code directly in Zigbee2MQTT.

**Temporary access.** Refresh device information and reopen the form. **Temporary access** lists commands supported by the current definition. Check the displayed IEEE address before sending.

- Select a PIN slot (1–20) or card slot (501–520) within the displayed range. Enter start and end as Unix timestamps in seconds. Zero uses means unlimited use. If available, enter the UTC offset in quarter-hour increments. The same offset applies to the whole interval.
- Enter the PIN as digits or the card number as eight hexadecimal digits. **Save or replace code** sends the entire entry and may overwrite an occupied slot. The module masks these credentials in outgoing debug messages. Verify the result on the device and protect broker and Zigbee2MQTT logs.
- Repeat the PIN slot to remove it. **Delete all temporary PINs** requires typing `ALL`. Only the confirmed form action can send these deletion commands. Reopen the form after changing devices.
- Existing component variables keep their IDs. Individual module actions for PINs, cards, timed unlocks and multipart keypad commands are disabled. Review custom actions. A timed unlock requires both a string `pin_code` and an integer `timeout` in seconds inside `unlock_door_with_timeout`.

**Managing PINs and fingerprints at the lock.** If the device exposes `credential_enroll` or `credential_delete`, send one complete command to the matching device instance with `Z2M_SendSetCommand` or `Z2M_RequestSet`. Check the member, role and credential ID before deletion. The module disables individual field actions and preserves existing variable IDs and custom actions.

- Enrollment requires `credential_enroll` with `type` (`pin` or `fingerprint`) and an integer `member_id` (1–999). Enter the PIN or present the finger at the lock.
- Deletion requires `credential_delete` with the same fields and an integer `credential_id` (1–998). Omit the credential ID for enrollment.
- The optional `administrator` field accepts `true` or `false` when supported. Follow the choices and limits in the device definition. The module never fills missing fields from previous reports.

Use `credential_status` to track progress. A delivery acknowledgement alone does not confirm completion. For numeric reports, the read-only flags `credential_id_valid` and `credential_code_valid` indicate whether the credential ID and result code are valid. An explicit `null` clears the corresponding flag and preserves the last number. An omitted field leaves both unchanged. The module processes reported numbers and their validity before `credential_status`. Use **On update** for repeated status reports.

**Keypad scripts.** Pass a complete `arm_mode` object to `Z2M_SendSetCommand`. A keypad response contains `mode` and the matching `transaction`. A panel status contains `mode` and any supported timing or sound settings. Use an **On update** event for repeated entries. When a matching response definition is present, the module processes a transaction number reported together with the action before updating the action. Use only the number from the current report.

**Commands without parameters.** A write-only command with an explicit empty field list allows device refresh. To invoke such a command that needs no special confirmation, pass an empty JSON object, for example `Z2M_SendSetCommand($id, [$property => new stdClass()])`. An empty list or `null` is rejected.

**Brightness.** Lights continue to use percentages. A standalone numeric `brightness` setting with its own scale uses device steps, such as 0 through 8. Refresh individual device information and check custom sliders, thresholds and archive comparisons. Archived values stay unchanged.

**Related settings.** If a MINI-ZBRBS exposes both fields, sending only the time can disable compensation when the current state is unknown. To specify both values, send them together, e.g. `Z2M_SendSetCommand($id, ['manual_calibration_compensation' => 'ON', 'manual_calibration_compensation_time' => 2.5])`. Check the device report afterwards.

## Visualization

The module selects the first applicable HTML-SDK tile, in this priority order:

1. Heating: setpoint, room temperature and heating-related features.
2. Switch/power metering: one or more switch channels, optionally power and energy measurements.
3. Window handle: closed/open/tilted state, alarms and supported buttons.
4. Security: contact, opening, tamper, smoke, gas, leakage or related alarms.
5. Actions: last button/remote action and available action values.
6. Sensors: temperature, humidity, soil moisture, illuminance, occupancy, presence and related values.
7. Symcon's standard visualization.

Disable an applicable specialized tile to allow the next applicable tile or the native visualization. Actuator/sensor combinations normally prioritize the actuator; **Use sensor tile** explicitly selects the sensor view when suitable values exist. Only relevant choices are displayed. Heating presets are configurable per instance; defaults are **18, 20 and 22 °C**. Tiles follow the Symcon theme and font, while semantic colors still mark alarms and states. Graph buttons are shown only for logged variables.

![Tile selection](imgs/Instanz_Visualisierung.png)

Lights, RGB/RGBW/RGBWW/tunable-white lights and covers use native Symcon presentations where appropriate. Only the actual state of a `light` expose gets the native light on/off role; auxiliary switches such as do-not-disturb or inching remain separate switches. Simple locks, fans and sirens use native switch, slider or enumeration presentations unless an appropriate combined tile exists.

Modern presentations are module defaults registered through `RegisterVariable*`. Existing variables are re-registered on Apply. User-defined profiles and presentations take precedence and are not overwritten. No new dynamic `Z2M.*` profiles or Symcon standard profiles are assigned as module defaults. Historical profile objects are not automatically deleted.

### Identify migration

> [!CAUTION]
> **IDENTIFY IS CREATED AS A NEW VARIABLE.** Update scripts, links and automations as needed to use its new ID and the string command `identify`, for example `RequestAction($newIdentifyVariableID, 'identify')`. Boolean `true` is not valid for the new action.

The retained Boolean variable keeps its ID, value, references, visibility, name, icon, description, position, profiles, presentations and custom action. Its ident becomes an internal legacy ident; only the obsolete module default action is disabled. Custom actions remain assigned and should be checked for continued compatibility. Old module calls are not automatically forwarded. Migration sends no identify command.

Settings already changed or removed by earlier Testing versions cannot be reconstructed automatically; inspect a backup if restoration is required. The new enum shows the last command sent through its action, not a persistent device state. Single-use commands appear as separate buttons and do not compete with a light's actual state switch.

### Temperature

Expose-provided minimum/maximum values determine the native temperature range. If missing, the per-instance fallback defaults to **−40 to 80 °C**. This changes presentation bounds only, not device values or the Zigbee2MQTT expose.

### Color temperature and color

For `color_temp`, the module adds `color_temp_kelvin` for native light control; the original property remains in Mired. Presets use a separate enumeration. Conversion is `kelvin = 1000000 / mired`, so the order of the bounds is reversed. For example, 200–454 Mired corresponds to approximately 2202–5000 K. If no bounds exist, the fallback is 1000–12000 K.

If the Zigbee2MQTT definition reports incorrect bounds, set both positive Kelvin bounds in **Color temperature visualization**. `0`/`0` restores expose-derived bounds. The override controls the native Kelvin range, clamps Kelvin actions and adjusts the derived white color; it does not change Zigbee2MQTT or the lamp's capabilities.

RGB/HS/XY exposes use integer Hex/sRGB values and the native color presentation without a module profile. Pure tunable-white lights additionally get a derived `color` value representing the white tone; this does not provide RGB control. Native RGB control and native light detail views remain available.

## Device maintenance and removal

Under **Advanced device settings → Device maintenance**:

| Action | Behavior |
| --- | --- |
| Interview device | Re-reads endpoints, clusters and basic attributes, useful after firmware changes or incomplete discovery. |
| Configure device | Runs the `configure` function of the Zigbee2MQTT device definition again. It may restore bindings, reporting intervals or device-specific settings. Not every definition supports it. |

Both require confirmation and may take up to two minutes. Wake battery devices immediately beforehand. After an interview refresh device information; after configuration refresh endpoint data as needed. Configure is not a factory reset or re-pairing operation and does not rename the device, but may replace manually tuned binding/reporting settings with the definition's defaults.

Zigbee2MQTT may also start an interview after an OTA update. Wait for it to finish, then select **Refresh device information**. Extension 6.18 reports the interview state. While an interview is running, after a failure or when endpoint lists disagree, the previous definition remains in place. Retry once the bridge inventory is current. Check the endpoint assignments used by your automations before running variable maintenance.

The reporting view counts identical entries once per endpoint when both the cluster and attribute are known. An omitted manufacturer code and `null` are equivalent. Different attributes, manufacturer codes, reporting intervals or change thresholds remain separate. Older data without attribute names may show several similar rows.

**Missing attribute names after an update.** Check that the corresponding bridge reports extension 6.18 for Zigbee2MQTT 2.x as loaded. Then select **Refresh device information** on the affected device. This imports the current definition and may update Symcon variables. Refreshing endpoint data from the cache alone may leave incomplete entries in place. No new interview or change to reporting on the physical device is required.

Under **Advanced device settings → Routing table**, **Refresh routing table** reads the selected router's routing table on Zigbee2MQTT 2.7.0 or later. The panel appears when the matching Bridge knows the router and its network address. The table shows all destinations, next hops, and route statuses for that router.

**Path to the coordinator** shows the last observed device path and its timestamp. It requires Zigbee2MQTT 2.x and a coordinator that reports route records. The Symcon extension collects these reports during normal operation for Z-Stack starting with **6.10** and for Ember starting with **6.11**. The form shows **No path observed yet** until the device has a record and uses Zigbee short addresses for unknown relays.

Under **Expert tools → Advanced device removal**, every action requires separate confirmation:

| Action | Behavior |
| --- | --- |
| Remove normally | Asks an online device to leave the Zigbee network. |
| Force removal | Removes the database entry without making the device forget the network key. Factory-reset it before pairing again. |
| Remove and block | Removes normally and adds the device to the blocklist. Remove it from the blocklist before pairing again. |

These commands do not delete the Symcon instance or its variables. Use force removal only when normal removal persistently fails.

## Device options

Known general options and device-specific `definition.options` appear under **Advanced device settings → Device options**, with current value, type and description. Selecting a row fills in the current value and opens the appropriate editor for that option. **Apply option** sends the change via `bridge/request/device/options`. A matching Bridge checks the response when available.

General options include `debounce`, `debounce_ignore`, `disable_automatic_update_check`, `disabled`, `filtered_attributes`, `filtered_cache`, `filtered_optimistic`, `homeassistant`, `icon`, `optimistic`, `qos`, `retain`, `retention`, `throttle` and `transition`.

Selecting `retention` shows the MQTT version last reported by Zigbee2MQTT. The expiry in seconds applies to Zigbee2MQTT device publications and requires `mqtt.version: 5` in Zigbee2MQTT. Symcon commands have their own expiry setting in the Bridge.

| Common option | Meaning |
| --- | --- |
| `transition` | Default transition duration, e.g. for lights. |
| `debounce` | Delays/combines rapid reports. |
| `optimistic` | Publishes expected state before device confirmation. |
| `retain` | Keeps the last MQTT message for new subscribers. |
| `filtered_attributes` | Removes selected properties from published payloads. |
| `disabled` | Disables the device in Zigbee2MQTT. |
| `qos` | MQTT quality of service. |

Use valid JSON for collections, for example `["battery"]` or `{"key":"value"}`. Attribute candidates come from exposes, the catalog, existing variables and saved values. The Bridge reports when Zigbee2MQTT requires a restart for changed options.

## Binding and reporting

Binding sends selected clusters directly from a source endpoint to a target device or group. Reporting controls automatic attribute reports and their timing/change thresholds. Unsupported devices, endpoints or attributes cannot be made to support these functions by selecting them in Symcon.

When endpoint data exists, the form displays endpoint names, input/output clusters, bindings and configured reporting entries. The overview reads the `bridge/devices` cache; there is no separate Zigbee2MQTT “read bindings” request. **Refresh endpoint data** re-reads that cache and is independent of the extension's `getDeviceInfo` request. Newly changed bindings may take time to appear.

After a successful interview reported by the extension, **Refresh endpoint data** preserves the confirmed details while the Bridge cache is unchanged or comes from a retained message. This also applies after restarting the device instance. A changed live list can supply new details. If the list is outdated, use **Refresh device information** after the interview has finished.

Selecting an existing binding prefills **Bind** and **Unbind** with the source, target, target endpoint, and cluster. For group IDs, Symcon looks up the name in the Bridge data or a matching group instance. If the group name is unknown, the target stays empty. Selecting an existing reporting entry prefills the wizard with the endpoint, cluster, attribute, intervals, and reportable change. Open the relevant dialog and confirm there to apply changes.

Targets are restricted to the same MQTT splitter and base topic, including devices/groups known by the matching Bridge without their own Symcon instance. **Bind** opens a three-step wizard. Select the source endpoint and target, optionally specify the target device's endpoint, choose a cluster, then review the selection. Leave the cluster unset to use Zigbee2MQTT's automatic selection. **OK** sends the binding request, and the result appears in the Binding section.

**Unbind** opens a separate dialog for the source, target and cluster. **Keep reporting when unbinding** sends `skip_disable_reporting`. **Clear bindings** is a separate action.

**Configure reporting** opens a two-step wizard. Select the endpoint, cluster and attribute. Use **Read reporting** on this page to query the device's current configuration. Select **Next**, then enter the minimum and maximum intervals and the reportable change. Enable **Use advanced options** to enter an optional JSON object. **OK** sends the configuration to Zigbee2MQTT and the result appears in the Reporting section. Small intervals increase radio traffic and battery consumption. Wake battery devices before reading or confirming.

## Variables and maintenance

Repeated reports with the same value still update the corresponding status variable. Use an update trigger for each report and a change trigger for value transitions. The last update time and the last change time remain independent.

**Single-channel inching**

On variants with a single-channel `inching_control_set`, Zigbee2MQTT requires both the enable setting and the duration. Enter whole seconds within the reported limits and step size. You can start with either setting. If the other value is unknown, the module holds the first input and leaves the display unchanged until it sends the command. A device report for the same field replaces the pending input without triggering a command.

When you enter the second value, the module sends both settings together. Subsequent changes reuse the last reported or successfully sent value of the other setting.

**Status changes in converter 26.143.0**

- On the **Moes AM43-0.45/40-ES-EB**, the read-only `moving` variable indicates direction (`UP`, `DOWN`) or a stopped motor (`STOP`). Position remains available separately.
- On the **Tuya TS0601_thermostat_4**, `system_mode` stays at `heat`. Use `running_state` with `heat` (heating) and `idle` (currently idle) in automations that track heating activity.

**SONOFF MINI-ZBDIM power-on delay**

Use `delayed_power_on_time` in automations only when the read-only variable `delayed_power_on_time_valid` is `true`. The first delay report creates this variable, even if the value is `null`. It indicates whether the stored delay is valid. It does not indicate whether delayed power-on is enabled.

| Report | Delay in seconds | Validity |
| --- | --- | --- |
| Valid number | Updated first, even for an identical value | Then `true` |
| `null` or invalid value | Last value and timestamps preserved | `false` |
| Field omitted | Unchanged | Unchanged |

The MINI-ZBDIM accepts 0.5 to 3599.5 seconds in steps of 0.5 seconds. Older converters may report `0`, which falls outside this range. If the device definition explicitly allows `0`, it remains valid and writable. The original delay variable keeps its ID.

**Timer target temperature**

For devices with the numeric `timer_mode_target_temp` expose, the first reported target or explicit `null` creates the read-only boolean `timer_mode_target_temp_valid`. It indicates whether the stored target is valid. It does not indicate whether the timer is running.

| Report | `timer_mode_target_temp` (°C) | `timer_mode_target_temp_valid` |
| --- | --- | --- |
| Valid temperature | Updated first, even for an identical value | Then `true` |
| `null` | Value and timestamps preserved | `false` |
| Field omitted | Unchanged | Unchanged |

The temperature's last update time tells you when a target was last stored. Use a change trigger on the validity variable for transitions, or an update trigger on it for every explicit report. Read the temperature only when validity is `true`. Out-of-range values and failed temperature writes also set validity to `false`.

The original temperature variable keeps its ID and controls. Older converters that omit the field when the target is cleared provide no explicit signal to invalidate it.

**Dynamic lists in automations**

Under **Advanced device settings → Variables**, you can add `<path>_report_status` and `<path>_count` separately for each readable MQTT list with an unambiguous element definition. Selection uses available reports without querying the device. The table shows examples. New property names need no module update.

The module reads `type: list` and `item_type` from the expose. Elements can be numbers, binary values, enumerations, text, composite objects or nested lists. The module checks the declared lengths, ranges, steps, binary tokens and choices. For example, `temperature_history__0` holds the first temperature and `records__0__samples__1` the second sample of the first record. The count always refers to the outer list. Positions start at zero. Repeated values are allowed. A field named `id` does not change the order.

New positional variables use the exposed type and unit. They are read-only even when the device accepts a complete list. Existing variables keep their IDs, types, custom actions and update order. A number previously stored as text stays text. Missing values keep their last reading. A value of the correct type can still update a position outside the declared range. Check the report status before using the values.

**Receiving a complete list**

After a complete, valid MQTT report, the existing string variable for the list, such as `schedule`, holds the entire JSON array. A shorter list replaces the old one. An allowed empty list produces `[]`. Order, duplicates and nested objects are preserved. In PHP, first check that the variable already contains a list, then use `json_decode(GetValueString($listID), true, 512, JSON_THROW_ON_ERROR)`.

A missing, incomplete, invalid or `null` list leaves the previous text intact. The same applies to messages with the retain flag. Receiving a list neither creates a missing main variable nor converts a variable of another type. Native FP400 zones continue to use the separate zone editor workflow.

**Upgrade note.** Identical valid reports now update the main variable too. Review event triggers and logging for this variable. Sending the list back on every update can cause a feedback loop. Receiving a report by itself sends no command.

**Sending a complete list**

Use the action on the list’s main string variable. Enter a JSON array, such as `[1.2,1.2,-1]` for a numeric list whose range permits those values. For example, a script can send two entries to a list named `entries` if its writable fields are `mode` and `hour`.

```php
$listID = IPS_GetObjectIDByIdent('entries', $deviceID);
RequestAction($listID, json_encode([
    ['mode' => 'eco', 'hour' => 8],
    ['mode' => 'auto', 'hour' => 18]
], JSON_THROW_ON_ERROR));
```

Supply the entire list in the intended order. The module sends one MQTT command with an array under the list property. It never fills gaps from old positions. Use `[]` only if you intend to send an empty list and the exposed minimum length allows it.

The list and its enclosing objects must allow SET. Elements and fields inherit access unless the expose restricts it. Include every writable field and omit read-only fields. Use the exact exposed values, including binary tokens. If any entry is invalid, missing a required field or contains an unknown or read-only field, the module sends nothing. Individual positions remain read-only.

Sending a list does not update its positions, count or report status. Wait for a device report before using those values. For write-only lists, the main variable stores the last successfully sent input. This is no confirmation from the device. Continue using the zone editor for native FP400 zones.

**Examples of optional report variables**

| List (example device) | Report status (String) | Count (Integer) |
| --- | --- | --- |
| Tuya faults | `faults_report_status` | `faults_count` |
| amina S alarms | `alarms_report_status` | `alarms_count` |
| Aqara FP400 radar targets | `targets_report_status` | `targets_count` |
| Inovelli VZM32-SN radar targets | `mmwave_targets_report_status` | `mmwave_targets_count` |
| Aqara ZNCWWSQ01LM feeding schedule | `schedule_report_status` | `schedule_count` |
| Philips Hue gradient | `gradient_report_status` | `gradient_count` |
| HALO+ weather alert interests | `weather_alerts_interest_report_status` | `weather_alerts_interest_count` |

**Trigger your automation using On update on the report status of the list you want to monitor.** Symcon writes the positional values from the message first, followed by the complete lists in their main variables. For each reported list, it then updates the count if it changed and writes that list’s status last. Identical reports still trigger **On update**. **On change** only fires when the status changes.

**Example with two lists.** If a device reports `faults` and `alarms` together, each list receives its own status. If the next message contains only `faults`, both `alarms_count` and `alarms_report_status` stay unchanged. An automation monitoring the alarm status will not run. If one list is invalid, the other is still evaluated.

| Script value | Meaning |
| --- | --- |
| `reported` | The list matches the expose. The count gives the number of reported positions. |
| `incomplete` | Some information is missing. For a usable partial list, the count covers only the positions received. |
| `invalid` | The list structure or a value is invalid. |
| `unknown` | No reliable report is available, for example after a restart, a topic change or a retained message. |

For example, on a Tuya meter read `faults__1` only when `faults_report_status` is `reported` and `faults_count` is at least 2. A count of 0 with `reported` means an empty list was received. Previous fault values remain stored. A different fault may occupy the same position after reordering.

The count keeps its previous value when no usable length is available. The initial 0 alone cannot establish that all faults have cleared. `reported` describes the received list, which may cover only a subset. Direct confirmation of native FP400 zones still uses `native_zones_valid`.

**After updating**, check automations that used `conflicting` or treated a change in `alarm_active` as a list event. The two exposes are independent. Monitor `alarm_active` directly for alarm changes. The list status no longer produces `conflicting`. A status may show `unknown` until the next live report.

**Aqara FP400 radar targets.** Zigbee2MQTT publishes new `targets` only when the [`tracking` device option](https://www.zigbee2mqtt.io/devices/FP400.html#options) is enabled. It defaults to off. Creating the two status variables leaves this setting unchanged. Previously published positions may remain cached after tracking is turned off.

A status of `unknown` with the initial count of `0` means that no reliable list is available yet. Only `targets_report_status = reported` together with `targets_count = 0` indicates that the device reported an empty list. Existing positional variables retain their last values. For example, read `targets__0__x` only when the status is `reported` and the count is at least 1.

The module processes overlapping list reports one at a time for each device. If processing stays blocked for more than five seconds, the module discards the waiting list data and sets the status to `unknown`. It still processes unrelated readings from the same message. A device or MQTT topic change invalidates the previous report. A script that starts later may already see values from the next report.

If writing a position or the complete list fails, the module sets the report status to `unknown` and waits for a new report. The previous count stays in place. If an optional status write is blocked or fails, the module retries locally after two seconds without rewriting the positions or the main variable. If the timer cannot start, the module checks the status the next time it synchronizes the device settings. The previous status may remain visible while Symcon cannot write the variable.

**Aqara FP400 native zone status**

Under **Advanced device settings → Variables**, an FP400 with native zones offers ten optional read-only variables. Create `native_zones_valid` first and select the details your automation needs. Selecting a variable does not query the sensor.

| Ident | Type | Meaning |
| --- | --- | --- |
| `native_zones_valid` | Boolean | The last directly verified zone list is still valid. |
| `native_zones_count` | Integer | Number of confirmed zones from 0 to 8, including disabled zones. |
| `native_zone_1_present` through `native_zone_8_present` | Boolean | A zone with this `zone_id` exists, even when disabled or unoccupied. |

**Use the count and individual zone values only when `native_zones_valid` is true.** Before the first confirmation, the initial values are unknown. A restart, device change, write attempt, failed direct read or conflicting MQTT report can invalidate the list. The last confirmed details remain available. A valid count of zero means the sensor confirmed an empty list.

For an automation involving zone 2, trigger **On update** on `native_zones_valid`. Check that it is true before reading `native_zone_2_present`. A successful [direct read](#read-fp400-device-zones-directly) through the Symcon Extension updates changed zone flags first, then the count if it changed, and finally validity. Validity updates even when the result is unchanged. Ordinary MQTT reports cannot confirm a list.

Use **On change** on an individual zone flag to detect a change in its existence. When reading several values together, wait for the final update of `native_zones_valid`. While Symcon writes each value in turn, validity may still be `true` from the previous confirmation. This avoids an extra transition to `false` during normal confirmations.

If a device or topic change temporarily prevents the module from checking the context, it immediately tries to set validity to `false`. After a blocked check or a failed status write, the module retries locally after two seconds without sending an MQTT request. If a direct read is pending, the module waits for its result or timeout. The previous value may remain visible while Symcon cannot write the validity flag.

To find a zone's mask or enabled state, look up its `zone_id` in `Z2M_GetFP400ZoneState($id)['zones']`. Existing variables such as `native_zones__1__enabled` still follow the MQTT list order. The second position can refer to a different zone than zone 2.

**Variable catalog**

The local catalog remembers definitions from exposes, payloads and system messages. **Refresh variables** rebuilds it from current data without deleting actual variables. Explicitly disabled/deleted definitions are retained while still relevant to the device. Composite exposes contribute their usable child variables, not an unusable composite parent.

| Catalog state | Meaning and action |
| --- | --- |
| Created | Exists; **Disable** prevents automatic recreation after later deletion. |
| Not created | Known but missing; **Create** explicitly creates it. |
| Disabled, exists | The object is retained; **Enable** permits recreation. |
| Deleted | A previously allowed variable is missing; use **Create** to restore it. |

Manual deletion is respected and does not lead to immediate automatic recreation. Newly received values can add definitions and permitted variables. OTA-capable devices retain stable `update__installed_version`, `update__latest_version` and `update__state` definitions when rebuilding; transient progress/remaining values are retained only while present in the latest payload. Unsupported devices do not retain historical OTA metadata indefinitely. Availability appears only when Zigbee2MQTT availability messages are received.

**Expert tools → Variable maintenance** inspects only direct child variables. Logged or referenced variables are protected. Clear candidates, uncertain review candidates and scan notices are separate. Deletion requires another ownership/protection check and explicit confirmation. The Bridge overview can open the owning instance but does not centrally delete these variables. Scan notices indicate incomplete/skipped checks, not deletion candidates. **Presentation changes** records replacement of old `Z2M.*` module profiles; it does not overwrite custom settings.

By default, the review list hides variables marked **Reported in MQTT state** in the last scan. Select **Show variables included in the MQTT state** to display them. The status shows how many review entries are visible out of the total. The filter leaves all protection and deletion checks unchanged.

If no MQTT status report is available after a restart, potential deletion candidates remain protected. They appear under review candidates with the label **Missing MQTT state**. Wait for a status report from the instance and scan again. A single report may contain only some of the values.

### Partial reports and reception history

The module removes recognized credentials such as `arm_code`, `pin_code` and `rfid_code` from incoming state reports before queuing them or using them for variable maintenance. This includes nested values and retained reports. For `code`, `pin` and `action_code`, the module checks for a lock or alarm context. Outgoing commands remain unchanged.

Applying the configuration also cleans both existing state buffers. Previous logs, archived values and messages on the broker remain unchanged. Review the support export before sharing it because it still contains device and instance details.

After a restart, link quality may arrive long before other properties. For each property, the instance stores the first and last confirmed MQTT report times, the source and the last time an expose was observed. History contains no measurement values. Each timestamp advances at most once per 24 hours. An unchanged value still counts as a report. Retained replays and local writes do not advance the MQTT timestamp.

The candidate lists show **Last MQTT report**, **Last expose**, **Source** and the age in days of the more recent observation. A dash means the timestamp is unknown. **Last written** refers to Symcon. Migration uses saved definitions, the variable catalog and cached state without treating old writes as MQTT timestamps.

- Uncertain variables remain protected for 30 days after migration or reassignment. A local write also protects the variable for 30 days.
- Reports received within 30 days and those received 31 to 90 days ago have separate labels. Both groups remain protected.
- Even after more than 90 days or with no known reception time, an absent property stays under review. Alarms and seasonal devices may remain silent for long periods.

**Reviewing a replacement**

1. Run **Scan stale variables** and inspect a row marked **Successor required**. Check the device definition to verify that another variable has taken over the same function. Check scripts and external automations that might dynamically reference the previous ID.
2. Under **Confirm a replacement**, select the previous variable and its successor. Both must be direct children of the same instance. The successor must have a current expose.
3. **Confirm replacement and rescan** checks this pair only. A new regular scan discards the association.
4. **Delete** requires separate confirmation. The module checks the assignment, reports, definitions, logging and detected references again immediately before deletion. A conflict leaves the variable in place.

For **native FP400 zones**, the number in `native_zones__4__enabled` refers to the fifth position in the MQTT list. Check `native_zones__4__zone_id` for the zone at that position. Reordering the list can assign a different zone to the same position.

Maintenance uses existing data without querying the sensor. When the directly verified list and the MQTT report agree, current fields stay out of the candidate lists. Native zone fields can appear under **Review candidates** for three reasons.

- **List position no longer present** means the directly verified list is shorter. A verified empty list covers every previous position.
- **Field missing at this list position** means the position still exists but a previously reported property is missing or was reported as `null`.
- **List position unconfirmed** means confirmation is missing or the MQTT report cannot reliably map the position to the verified list.

Maintenance protects positions in **all recognized dynamic lists**. If the same list property is defined more than once, its existing positions stay protected. Only that property loses status tracking. An existing status variable then shows `unknown`, and the last count is preserved. The module checks readable elements, data types and list fields. The expose defines the limits for values and list lengths.

For example, when a meter reports only one fault, `faults__1` keeps its last value. **Position missing from last list report** refers to that report. A fault may have moved to another position. If a target is still present and only its zone is missing, only the zone field appears under **Field missing at this list position**.

Maintenance flags incomplete or invalid reports separately. Positions remain unconfirmed until a usable report arrives, including after a restart or a retained MQTT message. Check `alarm_active` for the alarm state even when earlier alarm details are still visible.

Maintenance blocks deletion of protected variables even through older scan results. Variable IDs, last values and custom settings are preserved. Run the scan again after a new report or direct read to refresh the results.

## Operational notes

- Missing endpoints/bindings: refresh endpoint data and check the Zigbee2MQTT interview/cache. Refresh device information separately when exposes are missing.
- Device-information timeout: verify that Zigbee2MQTT and the matching extension are online; retry after startup has completed.
- Offline/sleeping device: check power, wake it and retry. A missing configure function cannot be fixed by retrying.
- Missing tile: inspect applicable/disabled tiles and exposes. Incorrect Kelvin bounds can be overridden in the presentation settings.
- Enum state commands preserve Zigbee2MQTT values. Covers may require `OPEN`, `CLOSE`, `STOP`, not Boolean or `ON`/`OFF`.
- Classic WebFront may show raw values/input fields for newly created native presentations until the browser page is reloaded. Reproduced independently of the module under Symcon 9.1 and reported under 9.0; tile visualization is unaffected.
- For support, use the instance's debug output or **Download debug data** and review exports before sharing them.
- In the debug window, `HelperTrace` entries for `processPayload` mark the start and end of MQTT report processing. Use `processPayload`, `SetValue` and `SetValueDirect` to follow received values and individual write attempts, including repeated values. For write failures, search for **Schreiben fehlgeschlagen** and the variable ID.

## PHP functions

### After a device or converter update

Select **Refresh device information** on the individual device and review the variables and scripts you use. Zigbee2MQTT's exposes define the endpoints, access rights, supported values and limits. The module makes no adjustments based on the model or firmware version. The [Aqara FP400 zone editor](../FP400ZoneEditor/README.en.md) is the device-specific exception.

- **Write access.** A state report cannot grant write access. Refresh the individual device to enable a first module action on an existing variable. A field that loses write access can still receive reports. A retired field keeps its last value. In both cases the module disables the affected default action. IDs, references and custom actions remain intact. Commands do not follow renamed fields.
- **Switch values.** Check `value_on` and `value_off` in the expose. If the converter swaps these values and the earlier mapping is known, `true` and `false` keep their meaning on the same variable ID. Scripts that send literal MQTT values still send those exact values. Use `TOGGLE` only when the channel offers it.
- **Locks and child locks.** Check all scripts and events first. If prompted under **Child lock mapping** on the instance form, choose the original meaning of `true` (`LOCK` or `UNLOCK`). Review legacy **Lock actions** before enabling them. A previously ineffective `false` may unlock the door. Confirmation itself sends no command. Operating the lock requires an unambiguous lock endpoint.
- **Choices.** For `motion_sensitivity`, `very_high` and `max` are available only when Zigbee2MQTT offers them. This also applies to scripts.

> [!WARNING]
> **IMOU ZD1-EN and other contacts.** If the definition changes from `alarm` to `contact`, the module no longer generates an alarm from contact reports. The old alarm ID may show a stale value. Move events, scripts and logging to the new variable. Check on the device whether `contact = false` means open.

**Button actions and translations**

The read-only string variable `action` stores the last button press. Its value display adds new actions to the list supplied by Zigbee2MQTT as soon as the button reports them. Use the exact reported value in automations, even if the display shows a translated label. For example, trigger on every update and check `action = single` to turn on the living room light on every single press.

If a translation is missing, the display formats the value for readability, for example `new_gesture` becomes “New Gesture”. Symcon logs a notice when the device first learns the value. Review missing labels under **Expert tools → Show missing translations** or in the Bridge bulk refresh report.

Learned values survive restarts and device refreshes. The module preserves custom displays. Choose **Reset to default** to use the module’s value display. Retained MQTT messages do not trigger button presses. The display learns up to 256 additional values per device of up to 256 bytes each. Further values still update the variable.

**Automation examples**

- **Switch tile.** A shared `state` with `ON`/`OFF` alongside individual channels such as `state_l1` and `state_l2` provides separate On and Off buttons under Global. Check the individual channel reports for the actual state of each channel.
- **Security tile.** Check `alarm_state` and `smoke` separately. A detector can report smoke even when the alarm level is normal. A missing report does not mean all clear.
- **Aqara KD-R01D and Lutron Z3-1BRL.** Use an update event to handle consecutive identical `action` reports. The converter detects gestures. The Lutron `onoff_read_response` option controls the coordinator's reply to the remote.
- **EnOcean Green Power.** Use an update event on `action` to handle each reported press. Two presses can produce the same value. A change event only fires when the value changes. The converter may discard copies of a radio frame before publishing to MQTT. If two identical reports reach Symcon, the module processes both.
- **IKEA E1525/E1745.** If the converter supports `action=motion`, use an update event on `action` and check for `motion` to handle each reported movement. Use a change event on `occupancy` for transitions between occupied and clear. One report can update both variables. Choose a single trigger for the same operation. If `action` comes first in the message, `occupancy` may still hold its previous value when the action is evaluated. A clear report leaves the last action intact.
- **Aqara E1 and FP300.** A missing `occupancy` value on the E1 does not indicate that the area is clear. Check the last update time as well. On the FP300, `pir_detection` and `presence` can differ. Evaluate each signal separately according to the purpose of your automation.
- **Moes ZM9LT1.** With a matching converter, `countdown` specifies seconds. Use `state` for the switch position. A zero countdown alone says nothing about the relay.
- **AVATTO TS0601_thermostat_14.** When Zigbee2MQTT exposes `state` as writable, you can use it to switch the valve. **Caution!** `OFF` stops heating in any mode. `ON` resumes the previous mode. Use `system_mode` to select the heating mode. If `state` was previously read-only, select **Refresh device information** on the device. Bulk updates do not grant an existing variable its first module action.
  If `boost_heating` or `scale_protection` disappears, existing variables keep their IDs, last values and custom actions. The module disables the retired module actions and never redirects their commands to `state`. Check scripts and events that use these variables.
- **Tuya TO-Q-SA1.** Check the update times of voltage, current and power separately. A new energy reading does not confirm that all three measurements are current. MQTT may repeat cached values.
- **Voltage readings.** For `voltage`, the module uses the unit in the current device definition. It stores 400 mV as 0.4 V and leaves 415 V at 415 V. If the definition does not clearly specify mV or V, raw values above 400 are still treated as millivolts. `battery_voltage` and channel readings such as `voltage_1` keep their own units. Refresh the device information after a converter change. The reading updates on the next report. Variable IDs, custom presentations and recorded history are preserved. Check any conversions in your scripts and thresholds in your automations.
### Script commands and responses

For known properties the module checks the required GET or SET access. An invalid value blocks the whole command. If rejected before the probe, `RequestSet` and `RequestGet` return status `invalid`. `SendSetCommand`, `Command` and `CommandExt` return `false` on this rejection. A `true` result from `WriteValue*` only confirms that action handling was invoked.

Free-form MQTT commands can still send unknown keys unrelated to known variables. Blocked or retired properties and undeclared switch channels remain protected. Review these commands and custom actions separately. The MQTT cache can add older values to regular reports. Never rely on these values alone to authorize a safety-critical action.

`InstanceID` is the device instance ID; `VariableID` identifies an actual child variable. Functions that send MQTT commands normally indicate sending success, not confirmed physical device state. Regular read requests are asynchronous. Values arrive later through MQTT.

| Signature | Behavior |
| --- | --- |
| `RequestAction(int $VariableID, mixed $Value)` | Uses the variable's actual action, including a custom action. Never call it recursively on the same variable inside its custom action script. |
| `bool Z2M_WriteValueBoolean(int $InstanceID, string $Ident, bool $Value)` | Calls the module action for a Boolean ident. |
| `bool Z2M_WriteValueInteger(int $InstanceID, string $Ident, int $Value)` | Calls the module action for an integer ident. |
| `bool Z2M_WriteValueFloat(int $InstanceID, string $Ident, float $Value)` | Calls the module action for a float ident. |
| `bool Z2M_WriteValueString(int $InstanceID, string $Ident, string $Value)` | Calls the module action for a string ident, e.g. `identify`. |
| `mixed Z2M_ReadValue(int $InstanceID, string $Property)` | Sends the named property with an empty string to `/get`. Known properties require GET access. This call does not check the filter list. |
| `bool Z2M_SendGetCommand(int $InstanceID)` | Requests only properties marked readable in exposes and not filtered; returns false when none exist. |
| `bool Z2M_SendSetCommand(int $InstanceID, array $Payload)` | Sends a generic JSON `/set` payload. |
| `array Z2M_RequestSet(int $InstanceID, array $Payload, int $Timeout = 10000)` | Sends a device write and waits for a correlated Zigbee2MQTT response when supported. |
| `array Z2M_RequestGet(int $InstanceID, array $Payload, int $Timeout = 10000)` | Requests properties and waits for a correlated Zigbee2MQTT response when supported. |
| `bool Z2M_Command(int $InstanceID, string $Topic, string $Value)` | Uses a path relative to the device. `request/set` and `request/get` use the transaction rules below. |
| `bool Z2M_CommandExt(int $InstanceID, string $Topic, string $Value)` | Sends an object/array JSON payload below the configured base topic, without the device topic. |
| `bool Z2M_SetColorExt(int $InstanceID, int $Color, int $TransitionTime)` | Sets a native RGB/HS/XY color with an integer transition duration in seconds. Returns false without a native color expose. |
| `array Z2M_GetVariableMaintenanceInputs(int $InstanceID)` | Returns exposes, merged and latest payloads, the matching Bridge ID, topic and IEEE address if available. `DeviceSupportsOTA` reflects only the local flag used in the Bridge scan. |
| `array Z2M_GetVariableMaintenanceData(int $InstanceID)` | Returns exposes, merged and latest payloads and the combined `SupportsOTA` result for an individual check, including the Bridge lookup when needed. Both functions read stored data. |
| `string Z2M_UIExportDebugData(int $InstanceID)` | Returns a `data:application/json;base64,...` URI containing the support export, not raw JSON. |

`Z2M_WriteValue*` calls the module action directly, bypassing a custom variable action. It returns `true` when the action returns, even if the module blocked the MQTT command. For `Z2M_ReadValue`, `Z2M_SendGetCommand` and `Z2M_SendSetCommand`, `true` indicates local handoff to MQTT. A blocked request or a detected send failure returns `false`. Read values arrive later on the state topic.

`Z2M_Command` uses a path relative to the device. Only `request/set` and `request/get` use the [device request with a reply](#confirmed-device-commands). Other paths report local handoff. `Z2M_CommandExt` takes the recipient and path relative to the base topic. It never probes for transaction support or waits for a reply. For example, `Z2M_CommandExt(12345, 'Room/Lamp/get', '{"state":""}')` uses `{BaseTopic}/Room/Lamp/get`.

Both functions take a JSON object or array encoded as a string. Invalid JSON, scalar values and blocked targets return `false`. The two device requests via `Z2M_Command` require a nonempty object with property names.

**Multiple Bridges.** Check the [MQTT network assignment](../Bridge/README.en.md). On the same gateway, `home` and `home/` count as the same base topic. If several Bridges match, the module blocks switching commands and ignores new state reports.

The form warning lists the gateway ID, base topic and the names and IDs of the affected Bridges. Variables show the last accepted values. Correcting the Bridge assignment clears the warning and allows the next valid report through.

**After a rename.** The module checks the configured topic and IEEE address against the last known Bridge lists. It stops sending if the device is missing from an available device list or the topic now belongs to a different target. Reports from a replacement leave existing variables untouched. Verify the IEEE address and update the topic on the existing instance. Without a device list or configured IEEE address, ownership changes may go undetected.

A relative command such as `right/set` can address an endpoint on the configured device. The module rejects it if the full path names a different device or group. You can still use `Z2M_CommandExt` to explicitly address another recipient. For requests using an IEEE topic, the module expects the reply under the current friendly name if known. Otherwise it uses the configured topic. The outgoing topic stays unchanged.

### Confirmed device commands

Use `Z2M_RequestSet` and `Z2M_RequestGet` on a device instance only. Pass a nonempty associative PHP array keyed by property name. A list, an empty array or a timeout below 1 ms returns `invalid`. The default 10,000 ms applies to the actual transaction. A probe, when needed, has a separate 1,500 ms timeout.

```php
$result = Z2M_RequestGet(12345, ['state' => ''], 5000);
if ($result['status'] === 'error') {
    $details = $result['error_details'] ?? [];
}
```

| `status` | Meaning for automations |
| --- | --- |
| `ok` | Zigbee2MQTT confirmed processing. The actual device value still comes from the state report. |
| `error` | Zigbee2MQTT reported a failure. `error` and `error_details` may give the reason and errors per property. Other properties may already have taken effect. |
| `sent` | The module handed a classic command to MQTT without waiting for confirmation. |
| `invalid` | The input or requested command path is invalid. |
| `unavailable` | The actual command could not be handed off. Possible causes include an ambiguous recipient, a disconnected gateway, an offline Bridge report or a failed probe. |
| `unconfirmed` | The transaction was handed off, but a valid confirmation from the same session is missing. Check the device state before trying again. |

The result includes `status`. An `ok` result includes `data`. An `error` result may omit it. The four locally generated statuses have an empty `data` array. The module removes its transaction ID, preserves reported error details and never retries the command or individual properties automatically.

`Z2M_Command(12345, 'request/set', '{"brightness":80}')` follows the same path as `Z2M_RequestSet(12345, ['brightness' => 80], 10000)`. The same applies to `request/get`. Its Boolean result is true only for `ok` or `sent`. Use the array-returning functions to distinguish these outcomes and inspect errors.

**How the module selects a command path**

1. The module checks the connection and recipient. An explicit `offline` report from the matching Bridge blocks the request. A missing Bridge or unknown version alone does not prevent a probe.
2. With a [confirmed stable version through 2.14.4](../Bridge/README.en.md#command-session), the module goes straight to `<device>/set` or `<device>/get` **for all device names**. A top-level `transaction` key in the payload represents an actual device property and also requires classic delivery. Both cases skip the probe.
3. Otherwise the module probes `<device>/request/get` with an automatically assigned transaction ID and no device attributes. It caches both confirmed support and a silent probe timeout for up to 60 seconds per instance, session and target. An unchanged assignment can reuse that result.
4. After a successful probe, the module sends to `<device>/request/set` or `<device>/request/get`. Only the first valid reply with a matching ID on the corresponding `response/set` or `response/get` counts. Only a silent **probe** timeout allows one classic command after the recipient is checked again. A rejected probe, a matching malformed response with no subsequent valid reply or a session change prevents fallback.

**Special names.** For `Room/request`, the transaction topics are `Room/request/request/set` and `Room/request/request/get`. Without permission for classic delivery, a silent probe returns `unavailable` and the actual property `transaction` returns `invalid`. `Z2M_CommandExt` also treats `Room/request/set` as a classic path to `Room/request`. For a confirmed request to `Room`, use the device instance for `Room`. The name check rejects [embedded `/get` or `/set` segments](../Configurator/README.en.md#configuration-and-everyday-use) with `invalid` before probing.

After a reconnect, a version change or an unconfirmed transaction, the module checks support again when needed. A session change before the actual command returns `unavailable`. A change after handoff returns `unconfirmed`. Reconnecting never triggers a switch command. Retained state reports can still trigger update events. Retained replies cannot confirm a request.

When reports overlap, the instance finishes writing the values of one report before processing the next. On a two-channel switch, an automation triggered by the first channel can still see the previous value of the second channel until it is written. Repeated values still trigger update events. Replies to follow-up requests can arrive during an update.

```php
RequestAction(12345, true);              // Switch variable ID
RequestAction(12346, 'OPEN');            // Cover state variable ID
RequestAction(12347, 'identify');        // New identify variable ID
Z2M_WriteValueString(23456, 'effect', 'blink');
Z2M_SendSetCommand(23456, ['brightness_step_onoff' => 10]);
Z2M_SetColorExt(23456, 0xFFAA00, 2);
```

In XY/HS/HSV modes with a separate brightness feature, changing color preserves brightness. Black (`0x000000`) has no hue, so that call succeeds without sending MQTT or changing brightness/color. Switch off using state/brightness. Without separate brightness, brightness can be derived from the color. The same semantics apply to actions on the color variable.

### Read FP400 device zones directly

With Symcon Extension **6.14** for Zigbee2MQTT 2.x, scripts can request native zones directly from the FP400. The device instance needs its IEEE address and native zone exposes. Confirm the extension update manually in the Bridge. **Read zones** in the [zone editor](../FP400ZoneEditor/README.en.md) continues to use the existing read path.

1. Get the device context with `$state = Z2M_GetFP400ZoneState($id)`. Stop if it returns `[]`. Check `native` and pass the current `scope` to `Z2M_RequestFP400ZoneCommand($id, 'read_direct', ['scope' => $state['scope']])`. A 24-digit hexadecimal command ID indicates dispatch. The results `busy`, `offline`, `unavailable` and `send_failed` provide no command ID. For `read_direct`, the extension must echo the ID as `transaction`.
2. Check the state again later. Use only `result.zones` and `result.revision` when `scope` is unchanged, `result.id` matches the command ID and `result.status` is `direct`. An empty list is valid. Ordinary MQTT updates can change the top-level `zones` field.
3. Treat `unavailable`, `read_failed`, `invalid_zones` and a missing confirmation after 15 seconds (`unconfirmed`) as failed reads. Older extensions do not answer the request. The module never falls back to the MQTT cache.

[Manual backups in the zone editor](../FP400ZoneEditor/README.en.md#back-up-device-zones-manually) use this direct read. The additional `firmware` field in `Z2M_GetFP400ZoneState` contains the last reported installed version or `null`.

**Area masks from Extension 6.19.** If `areaSupported` is true, add `'areas' => true` to the direct read request. Only use `result.areas` and `result.areaRevision` after the same transaction checks. The keys `entry_exit_mask_hex`, `interference_mask_hex` and `edge_mask_hex` each hold 80 hexadecimal characters. An all-zero mask is empty. Set bits in the last mask exclude cells. If `invalid_areas` is returned, check the installed extension. The [zone editor](../FP400ZoneEditor/README.en.md#edit-area-masks) handles confirmation, rereading and the single-mask write. The ordinary MQTT state can include cached fields and cannot confirm the write.

A zone list received before a command cannot confirm that command, even if processing was delayed. A queued MQTT report cannot replace zones read directly in the meantime. Other values in that report, such as occupancy, are still processed.

Use the supplied revision in scripts. Symcon may reorder each zone’s fields when passing data between instances. Computing a SHA-256 hash directly from the re-encoded response can therefore give a different result. The device instance calculates the revision from the list in ascending zone ID order with fields in the order `zone_id`, `mask_hex`, `enabled`.

During a [restore](../FP400ZoneEditor/README.en.md#restore-selected-device-zones), the editor passes the preceding command ID in `previousCommand` with each subsequent request. If another command completed in the meantime, the device instance returns `refresh`. If dispatch of a write or removal is uncertain, read the zones again before editing.

## Actions and further information

Writable variables support Symcon's standard “set value” action. Additional instance actions cover toggle, timed on/off, brightness/color-temperature steps and movement, transitions, color and scene recall. They appear only when their required idents exist. See the [complete action reference](../actions/README.en.md). Scenes must already exist and be supported by the target.

[Changelog](../CHANGELOG.en.md) · [Beta migration notes](../docs/BETA_RELEASE_NOTES.md) · [Library documentation](../README.en.md) · [License: CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)

The module is free for non-commercial use. Donations are optional: [PayPal](https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW), [Amazon wishlist](https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share).
