# Unreleased

[Deutsch](CHANGELOG.md) | [English](CHANGELOG.en.md)

This changelog covers version **7.0** for Symcon 9.1. The published **5.43** beta (`ce8aba0de27c8e9a6ffbaa91759009fb34d11806`) is the baseline for changes shared across the 6.x series.

> [!CAUTION]
> **Upgrading from 5.x creates a new string Identify variable.** The new variable expects `identify` instead of `true`. Review existing scripts, links and automations and point them to the new variable ID where necessary. The old Boolean variable retains its ID, value, existing visibility and user customizations; only its obsolete module default action is disabled. Custom actions are retained. Old module commands are not forwarded automatically.

Variables hidden or custom actions removed by earlier testing versions are not restored automatically: the previous settings were not recorded and must be checked against a backup where necessary.

## 7.0 compared with dev_V6

- **[Configurator](Configurator/README.en.md).** Device discovery and **Refresh lists** now update the open form in place. Unchanged device and group tables retain their filters and scroll positions.
- **MQTT routing.** Device and group debug logs explain why Symcon blocks a command (`MQTT-Versand`), discards a message (`MQTT-Empfang`) or stops an information refresh (`LoadDeviceInfo`). Reasons include a mismatched IEEE address or an ambiguous MQTT topic.
- **Lock credentials.** Enrollment and deletion require a complete [command](Device/README.en.md). The module disables individual field actions. Two read-only flags indicate whether the credential ID and result code are valid.
- **Numeric write limits.** After single and bulk updates, the [device module](Device/README.en.md) checks actions and script commands against current limits and step sizes before sending. One invalid value cancels the entire command.
- **Buttons.** The [value display](Device/README.en.md) learns new `action` values on the first press and keeps them across device refreshes and restarts. Symcon reports missing translations once per learned value.
- **Door lock access codes.** Submit the slot and PIN or RFID together in the [device form](Device/README.en.md). Deleting a user requires re-entering the slot. The module masks the command in debug output and disables individual code actions. Review existing scripts.

- Variable maintenance in the Bridge now has three independently collapsible sections for stale variables, custom profiles and presentations, and variable names and translations.
- The Bridge, Device and Group forms hide review candidates included in the MQTT state by default. A checkbox reveals them. The status shows the visible and total counts.

- Added German labels for double click, long press, switch on and off, internal temperature and external temperature measurement errors.

- **32-bit systems.** Devices and groups process MQTT reports again. Bridge diagnostics, FP400 zones and MQTT requests now handle timestamps and transaction IDs beyond the 32-bit integer range.

- **Device commands.** Zigbee2MQTT exposes determine switch values, choices, limits and access for each property. Model and firmware no longer override those definitions. Refresh the individual device and check existing [automations](Device/README.en.md#after-a-device-or-converter-update), especially `TOGGLE`, `motion_sensitivity` and lock actions. Existing IDs and custom actions remain intact. The module disables retired default actions.
- **Caution!** When `contact` replaces `alarm` (for example on the IMOU ZD1-EN), the derived alarm is gone. Move scripts, events and logging to `contact` and check the polarity. The old alarm ID may show a stale value.

- Both FP400 overviews adjust the position and size of zone numbers to the available space. Numbers stay inside their zones even when the floor plan is rotated or masks are hidden. If space is too limited, the number appears only in the legend.

- The FP400 **Views** menu offers **Configuration view**, **Zones + areas** and **Software zones + areas**. The last view hides all device zones. Both overviews use orange hatching for overlaps with interference sources and red hatching for overlaps with the excluded boundary. The lines cross where both masks overlap a zone.

- The FP400 **Zones + areas** view combines device zones and area masks from one direct read. You can show or hide each layer independently.

- The FP400 zone editor lets you draw entry and exit areas, interference sources and excluded boundaries with Symcon Extension 6.19. You can include all three masks in a backup, compare them visually and restore them individually. Existing backups remain usable and leave these masks untouched.

- The [configurator](Configurator/README.en.md#configuration-and-everyday-use) warns about ambiguous MQTT names. Existing names such as `Room/request` support [device requests](Device/README.en.md#confirmed-device-commands) after a successful probe. Classic commands and scenes require fresh, non-retained reports of `online` and a stable version through 2.14.4. The module blocks unsafe fallback commands and rejects new ambiguous names. Existing names stay unchanged.
- When creating groups or renaming devices and groups, the Bridge checks new MQTT names for conflicts in both directions. The configurator lists both affected names. Devices and groups with the topic `0` can receive messages again.
- The Bridge keeps its last valid device or group inventory when an MQTT list is malformed. An empty list `[]` still clears the corresponding inventory.
- Recipient checks now treat `home`, `home/` and `/home` as the same configured base topic on the same MQTT gateway. When multiple Bridges match, device and group switching commands and scenes are blocked until the assignment is unique.
- After a rename or removal, devices, groups and the Bridge check known assignments to protect existing automations from commands and reports for a different recipient. The configurator respects bound IEEE addresses and group IDs regardless of list order.
- MQTT requests that wait for a reply accept the first valid response received before the deadline on the expected topic and connection. Device transactions require a matching ID. Legacy Bridge and Extension replies without an ID follow [specific matching rules](Bridge/README.en.md#mqtt-confirmations-and-timeouts). Retained replies cannot confirm these requests. Partial failures preserve individual property errors. The module never resends a device command after a response timeout.
- After a reconnect or version change, the module checks transaction support again when needed. Reconnecting never replays device commands. Retained online and version reports cannot enable classic commands for names ending in `/request`. Device lists, endpoints and groups remain tied to their MQTT connection and base topic.
- Devices and groups process overlapping MQTT state reports in order per instance. Identical values can still trigger update events. Earlier FP400 zone reports cannot confirm later commands. Delayed calls no longer overwrite newer Bridge diagnostic results.
- The device now detects readable MQTT lists from their exposes, including nested lists and objects. Each list has its own optional report status and count. New positions use the exposed types. Existing IDs, variable types and update events are preserved. Maintenance protects missing positions and fields, including in older scans.
- Complete, valid MQTT lists now update the existing string variable as a JSON array after the positions and before the count and report status. Identical lists also trigger On update. Review automations and logging. Incomplete, invalid or retained reports leave the last valid text intact.
- You can now send complete writable lists as JSON arrays using the main variable. The module checks permissions, types, lengths and values before sending. Invalid entries stop the entire command. Individual positions remain read-only.
- Lists use positions and allow repeated values. Monitor `alarm_active` directly for alarm changes. List status no longer reports `conflicting` based on a separate property.
- The FP400 retries blocked context checks and failed status updates locally. Returning to a previous topic no longer revives an old zone confirmation when a check was temporarily blocked.
- The Aqara FP400 offers ten optional read-only variables in the variable catalog. Automations can check zone list validity, the number of zones and whether each native zone exists by its stable zone ID.
- Variable maintenance protects native FP400 zone fields from deletion. Review entries distinguish removed list positions, missing fields and unconfirmed assignments.
- Variable maintenance protects device and group variables when the MQTT state cache is empty, including pending deletion requests.
- Device and group maintenance keeps a per-property history across restarts. Partial reports and age alone never qualify a variable for deletion. Confirm a replacement in the same instance before requesting deletion. Protection is checked again at confirmation.
- The FP400 zone editor accepts valid direct responses even when Symcon reorders the fields within a zone. Backup, comparison and restore still verify the complete zone list.
- The FP400 zone editor checks local names and intervening zone commands during a restore. It stops on errors. If a progress update is lost, the tile requests the status without repeating a write.
- The FP400 zone editor restores selected device zones and optional names after confirmation. It shows progress for each zone and checks the full list directly on the sensor before the first write and after each transfer.
- The FP400 zone editor compares a backup with zones read directly from the sensor. It lists missing and additional zones, changes to names and enabled states, and shows mask differences on the grid.
- The FP400 zone editor lists saved backups. You can export JSON files, review and import them, and confirm deletion of individual backups. Importing leaves sensor zones unchanged.
- With Symcon Extension 6.14 or later, the FP400 zone editor can read device zones directly from the sensor, let you review them and save separate JSON backups in Symcon with names and a comment.
- The FP400 zone editor rejects malformed zone lists in full. Saving or removing a zone is confirmed only when all other device zones also match the expected state.
- With Symcon Extension 6.14 for Zigbee2MQTT 2.x, scripts can read native FP400 zones directly from the sensor. The device instance matches the result to the corresponding read request. Confirm the extension update manually in the Bridge.
- Single-channel inching (`inching_control_set`) now displays `ENABLE` and `DISABLE` correctly. The module sends the enable setting and duration together and waits for missing input.
- Added German labels for inching, button actions, regulator mode, occupancy timeout and Efekta air freshener settings.
- On the SONOFF MINI-ZBDIM, the read-only variable `delayed_power_on_time_valid` indicates whether the power-on delay is valid. **Important:** A `null` or invalid report preserves the last delay. Use it in automations only while the status is `true`. Commands follow the range and step in the device definition.
- For numeric `timer_mode_target_temp`, the new read-only variable `timer_mode_target_temp_valid` indicates whether the stored timer target is valid. A `null` report preserves the last numeric value. Automations should use it only while the status is true.
- Clearing all bindings of a device uses the target payload key expected by Zigbee2MQTT.
- Discovery reads earlier status reports from the local MQTT 5 snapshot. An empty result clears stale matches. Older clients continue to work without configuration changes.
- Discovery uses local message observation on newer MQTT5Klient versions and remains compatible with older clients. New or reassigned devices can reuse the last availability received by their Bridge when the gateway, base topic, device topic and IEEE address match. Existing installations require no reconfiguration.
- Discovery and the Bridge recognize the MQTT 5 Client from MQTT5Klient and the original Mosquitto package. Existing gateway connections are preserved. The Bridge now honors saved QoS and expiry settings for the standalone client as well.
- Devices and groups produce fewer debug entries for large MQTT reports. Received values and repeated write attempts remain visible. Failed writes identify the variable and its ID.
- The Bridge scans for stale variables faster on larger networks. It checks the device list once per scan for unambiguous matches and queries only instances for references.
- Mapping device variables and building HTML tiles take less time. Opening a device form now fetches the device list from the matching Bridge only once.
- Repeated device reports still refresh the last update time and fire update events. If the value stays the same, the last change time remains unchanged. This also applies to the Aqara FP400 occupancy zones.
- Discovery exports the Docker configuration for Zigbee2MQTT without MQTT credentials. The Bridge checks for a newer stable version on request and links to the official installation and update guides. Perform updates, stable/Dev switches and restores in the installation environment.
- Targeted routing-table requests show MQTT 5 broker rejections with their reason codes. Accepted requests still wait for the router to respond.
- With a current MQTT 5 Client, the Bridge displays broker limits and warns when the configured QoS exceeds the broker maximum.
- Discovery finds Zigbee2MQTT installations through an existing MQTT 5 Client connection when the client subscribes to their online states.
- The `retention` device option shows whether Zigbee2MQTT last reported MQTT 5. The expiry applies to device messages published by Zigbee2MQTT.
- The MQTT 5 branch reports broker rejections and their reason codes for individual QoS 1 or 2 requests. On a response timeout, it distinguishes broker acceptance from the missing Zigbee2MQTT response. This requires an MQTT 5 Client with per-publication confirmations.
- The network map shows the broker acknowledgement for the current MQTT 5 scan at QoS 1 or 2. A rejection or a lack of matching subscribers ends the local wait and preserves the last complete topology.
- The OTA centre shows the broker acknowledgement for a confirmed OTA start at MQTT 5 QoS 1 or 2. A rejection or a lack of matching subscribers ends the local wait and records the reason code in the results.
- `Symcon-9.1_MQTT5` requires Symcon 9.1. The `dev_V6` branch remains available for Symcon 9.0. Upgrade Symcon first, then switch the existing module library to the new branch.
- Row selection fills in the device and endpoint for group members and the fields for group scenes, group options, device options, bindings, reports, and network security. Changes have separate actions.
- The binding and reporting wizards send their requests only after final confirmation. Advanced reporting JSON parameters are included only when the advanced options are visible.
- The binding wizard disables clusters that are incompatible with the selected device endpoints based on known capabilities. Device and group options show the matching editor for numbers, switches, choices, attribute lists, or text and JSON.
- The network map uses native fullscreen and lists connections in both directions for the selected device. It can open the corresponding device instance and query the routing table of a supported router on demand. Selecting a device reads cached data without starting a scan.
- The device form and network map show the last observed path to the coordinator with a timestamp after the extension captures a path. Z-Stack requires extension 6.10 or later, and Ember requires 6.11 or later. The library bundles 6.11 for Zigbee2MQTT 2.x and 6.09 for 1.x.
- Starting and scheduling OTA updates use a shared confirmation dialog with the device, action, and both firmware versions. The request is sent after confirmation.
- The bridge stores Zigbee2MQTT backups outside the WebServer directory. Applying the bridge configuration moves existing module backups and preserves files with matching names.

## New

- The [Bridge](Bridge/README.en.md) exposes the last reported Zigbee2MQTT commit in the read-only `commit` variable so you can distinguish development builds with the same version number.

- **Temporary access.** The [device form](Device/README.en.md) accepts complete PIN and card entries when supported. Deletion requires confirmation.

- **Discovery and configurator.** Discovery recognizes existing configurators even with leading or trailing slashes in the base topic. If several match, creation and migration are unavailable for that target. The configurator shows the matching Bridge name and ID. The Bridge warns before saving a base topic already used on the same gateway.

- **Bridge, devices and groups.** Configuration forms warn when multiple Bridges share the same MQTT gateway and base topic. They list the matching Bridges by name and ID. Symcon logs each conflict once. Existing recipient checks remain in effect.

- **Bridge.** **Check variable names** now appears under **Advanced administration → Variable maintenance** together with its results, rename actions and JSON export.

- **Bridge.** Under **Check variable names**, each suggestion list now has its own **Apply all** button. The preview includes filtered rows. Names change only after confirmation.

- **Devices.** The German catalog now recognizes 18 additional labels for battery voltage, countdowns L4 and L5, single-button mode, manual calibration and radar targets. Existing names stay unchanged until you confirm a rename in the Bridge.

- **Bridge.** **Check variable names** finds exact and possible translations locally, including older and dynamically created variables. Review and confirm several names together and download missing keys as JSON.

- **Bridge.** After **Update instances**, you can review and confirm translations of existing English default names individually. Custom names are preserved.

- **Bridge.** After **Update instances**, the bridge lists each new variable by device, name, ident and ID. Missing translations and errors appear in separate lists. Download the missing keys as a JSON translation template.

- **Network map.** Export full RAW data to a private JSON file or retrieve it in blocks, even when it exceeds the script output limit.

- Requires Symcon 9.1 or newer; all six modules use `IPSModuleStrict`. Create a complete backup before upgrading from 5.x or an earlier testing version. Downgrading requires restoring that backup.
- Native Symcon presentations for switches, enumerations, measurements, brightness, color, shutters, duration and date/time replace automatically generated module default profiles. Custom profiles and presentations continue to take precedence. Old `Z2M.*` profiles are not deleted globally; review scripts that depend on profile names.
- Custom, Symcon-theme-aware tiles for heating, switches with optional measurements and multiple channels, sensors, security devices, window handles and actions. Archive charts are offered only for logged variables. Lights and shutters use native Symcon presentations; separate RGB/tunable-white HTML tiles are not included in the current distribution.
- Heating presets, fallback temperature ranges and Kelvin limits can be configured per Device instance. Derived Kelvin and color values support suitable native light presentations and presets.
- A local variable catalog supports individual and multiple selection, explicit creation, disabling, re-enabling manually deleted variables and showing presentation changes. A manual rebuild considers current exposes and known payloads.
- Instance-local variable maintenance detects stale variables. Archived or referenced variables are protected; each deletion is checked again and confirmed individually. The Bridge provides an overview separated by MQTT connection and base topic but does not delete variables centrally.
- Device options have typed editors for Boolean, enum, number, text, JSON and attribute lists. Known values and device-specific option definitions are displayed together.
- Binding and reporting provide endpoint, cluster, attribute and target selection, display the existing configuration and allow explicit refresh of endpoint information from the matching Bridge cache.
- Device maintenance supports a new interview, reconfiguration and confirmed normal, forced or blocklisting removal from Zigbee2MQTT. This does not automatically delete the Symcon instance.
- Group management covers members including endpoints, group options and Zigbee scenes. Selecting a row in either member or device list fills in the device and endpoint. Group selections remain restricted to the matching MQTT connection.
- A new Network Map module provides asynchronous scans, topology, link quality, routing, search, filters, adjustable views, Symcon's native expanded view and export. A full network analysis requires confirmation and may temporarily load the Zigbee network.
- Central OTA management for explicitly supported devices: checks, updates, downgrades, custom firmware URLs, scheduling, unscheduling, cancellation, progress, remaining time and result overviews. The UI prevents multiple updates from being started simultaneously.
- Extended Bridge diagnostics include health checks, coordinator checks, events, warnings, errors and unsupported or incompletely interviewed devices.
- Extended pairing controls offer target selection and a time limit, together with blocklist and passlist management. Changes to the restrictive passlist require security confirmation.
- Zigbee2MQTT backups are saved as ZIP files on the Symcon server. Large responses are bounded and processed incrementally; a direct Base64 export through the public PHP interface is not offered.
- An install-code catalog provides masked display, resending and confirmed deletion, alongside Touchlink scanning, identification and confirmed factory reset. Stored install codes are not encrypted and may be included in Symcon backups.
- Confirmed Bridge expert actions support selected administrative commands, with clear feedback and deliberately chosen JSON parameters.
- Additional flow-plan actions support toggling, transitions, Kelvin color temperature and scene recall; transition actions are restricted to suitable Device and Group instances.
- Complete English library and module guides, synchronized beta/migration notes and a consolidated changelog. Earlier chronological development notes remain available as explicitly labeled history.
- Development tools provide isolated MQTT device simulation and missing-translation searches, together with substantially expanded regression checks and internal helper diagnostics.

## Fixes

- The network map keeps the previous topology when a scan response is malformed. Explicitly empty lists remain valid.
- The network map stores identical links once and reports how many duplicates it skipped. Conflicting entries leave the previous map intact.
- The shared DebugHelper masks sensitive fields in structured MQTT diagnostics. The bridge and configurator no longer log incoming MQTT frames as hex data.
- Devices and groups remove recognized credentials such as `arm_code` before queuing state reports. Variable maintenance and support exports also filter older state buffers.
- **Device refresh and commands.** Commands without parameters no longer block variable creation. Temporary credentials, timed unlocks and keypad commands are validated as complete requests. Review custom actions on individual fields.
- **Brightness.** Standalone numeric settings use the device scale. Review custom sliders and automations after refreshing individual device information. Light controls keep their percentage scale.

- **Lighting groups.** A complete group refresh blocks writes to unavailable lighting functions, including scripts and presets. Custom actions, IDs and archives remain intact. If the colour mode is missing, the group uses a supported colour space. **Caution:** After membership changes, review your automations and select [Refresh group information](Group/README.en.md). A blocked value prevents the entire command from being sent.

- The bridge ignores invalid values for permanent `permit_join` and empty or non-string `last_seen` values. For each MQTT network, it warns only when permanent joining becomes enabled or `last_seen` changes to a format other than `epoch`. The `last_seen` warning includes the MQTT topic and reported value.

- **Device updates.** A type conflict preserves the existing variable ID and settings. The module logs a warning and suspends value updates and module actions for that variable. When an expose loses write access, a bulk refresh also disables the previous default action. Custom actions remain intact.

- **Endpoint cache.** Refreshing the cache preserves confirmed cluster, binding and reporting data when the cached entry has not changed. Replaying a retained device list after a live interview report on the same connection no longer restores removed endpoints.

- The model and documentation link remain available if the device image cannot be downloaded. The module recognizes WebP images served at PNG addresses, including the SBTR-001AEU image. Refreshing device information manually retries missing images.
- **Reporting.** Extension 6.18 for Zigbee2MQTT 2.x preserves shared attributes and reduces device response sizes. The view keeps older rows without a clear attribute identity separate. If names are missing, select **Refresh device information** on the affected device after updating the extension.

- **Device interviews.** Extension 6.17 for Zigbee2MQTT 2.x reports incomplete interviews. Devices and groups retain their previous definitions when intermediate results are detected. Commands to numeric endpoints missing from a confirmed inventory are rejected. The reporting view combines identical entries per endpoint.

- **Network map exports.** The direct JSON result switches to compact formatting when needed and returns an empty string with a notice if still too large. File sets share a snapshot and a random filename suffix to avoid overwriting simultaneous exports.

- **MQTT reconnects.** Late replies from a previous session no longer confirm pending Bridge, Extension or watchdog requests. Availability reports received during an outage no longer refill the Bridge cache. An interrupted RAW scan preserves the last topology and requires a manual restart.

- The security tile distinguishes alarm levels and shows active alarms even when the contact is closed. Retired alarm and contact variables no longer provide status information.
- **Voltage.** With an explicit unit, the module now handles `voltage` readings at or below 400 mV and above 400 V correctly. The switch tile and its history chart label channel readings in mV correctly. Existing archive values are unchanged.
- **Light groups and scenes.** After a complete refresh with extension 6.16 (2.x) or 6.12 (1.x), unsupported lighting values no longer persist in the group cache. Existing variables are preserved. The group option `transition` accepts fractional seconds and rejects negative values before sending.

- For a shared `state` with `ON`/`OFF` and individual channels, the switch tile provides separate global On and Off buttons. The tile opens correctly before a history metric is selected. Long channel lists and the history view scroll on small tiles.

- If switch values are reversed, an existing variable keeps its previous Boolean mapping when known. Review unresolved mappings and previously blocked lock actions before enabling them.
- Overlapping MQTT list reports no longer mix positional values. A device or topic change keeps the previous report invalid.
- A failed `alarm_active` write no longer signals a false all-clear. The module also recovers missed status updates when retry setup fails.
- Devices and groups reuse translations and metadata within a single call. State tiles display the final state of each MQTT report. Variable writes and individual button presses are preserved.
- The configurator requests missing lists in the background. Classic discovery limits the time spent waiting for messages. The network map retains the current view during scan status updates.
- Extensions 6.12 for Zigbee2MQTT 2.x and 6.10 for 1.x build device lists faster. The 2.x extension preserves group features for circular device objects.
- Reported Zigbee brightness levels are rounded to the nearest whole percentage so that the reported and requested percentages agree for common device ranges.
- Late MQTT responses carrying a transaction ID can no longer complete a new request through a reused ID after a timeout. ID allocation remains monotonic across configuration changes and restarts.

- The new identify migration was also verified on a real Symcon 9.1 test system with visible and hidden legacy variables, custom profiles, presentations, working custom actions and repeated execution.
- Color and brightness commands are independent: color commands no longer implicitly include the current brightness. Black and missing or unusable brightness values are handled correctly; HSV/RGB conversions have been hardened.
- Native numeric parameters are registered with the correct Integer/Float type and satisfy stricter validation in Symcon 9.1. Units, millivolt-to-volt conversion and subsequently received temperature/dew-point values are handled consistently.
- Read-only exposes receive no action. Writable text values use compatible value input; status text receives no presentation that requires an action. Presets retain fractional values and special enum values, avoid duplicates and can be restored explicitly.
- Switch values are not marked successful prematurely; repeated incoming values update the write timestamp again. Partial MQTT payloads are merged, nested objects are retained and lists are replaced as a whole. GET requests include only readable, unfiltered properties.
- Large exposes, device, discovery and transaction data use bounded or compressed buffers. Forms use caches, Discovery can refresh stale data asynchronously, and catalog changes are batched rather than saved repeatedly.
- Configurators and group lists distinguish MQTT connections even when their base topics are identical. Already assigned instances remain visible when the physical device is missing; creating or moving configurators and changing properties require the relevant user selection.
- Device-image downloads verify TLS, size and image format (PNG or WebP). Direct Discovery connections using MQTT over TLS verify the certificate and hostname unless explicitly disabled; there is no automatic fallback to an unencrypted connection. Credentials, tokens and install codes are masked in the designated diagnostic outputs.
- Exposes migrations retain recovery data, user customizations and controlled error states. Temporarily unavailable instance interfaces during module updates no longer cause the known form/timer warnings. OTA status messages no longer cause a recursive MessageSink storm.
- Additional German device, energy, protection, weather and mode translations have been added. Missing enum/preset translations are detected again; diagnostic reports include the necessary information without exposing the secrets intended to be protected.
- The extension installation path has been corrected; read failures abort installation. Additional MQTT subscriptions by the extension have been removed. Installation and updates occur only following a user action.

- Since extension 6.09, missing device definitions and errors while resolving an individual member's group exposes no longer abort the group query. Group metadata and available features of the remaining members are still returned; affected devices are logged and tried again on the next query.

- Both Symcon extensions have been updated to version 6.08. Group queries use the exposes resolved by Zigbee2MQTT for the current device and its options. Dynamic features are no longer missing from groups; older definitions remain supported.
- OTA detection in both extensions considers the current definition field `ota`, including explicitly disabled support. The older `supports_ota` field is used only when `ota` is absent. Extension updates continue to be initiated manually through the Bridge.

- Discovery again offers moving incorrectly connected or disconnected configurators. The existing configurator and target connection are selected explicitly; identical base topics on different MQTT connections are still not merged automatically.

- The switch symbol remains identical in the on and off states. The unsuitable symbol name for the on state has been corrected.

- Identify migration leaves the visibility, names, icons, descriptions, positions, presentations, profiles and custom actions of existing Boolean variables unchanged. The new enum variable is created in addition to the old variable. Repeatedly applying the configuration also preserves subsequent user changes to the old variable. Migration sends no device command and can be resumed after an interruption.

- For lights, only actual state variables from `light` exposes receive the on/off role, including devices with multiple endpoints. Additional options such as Do not disturb, delayed switching and pulse operation remain actionable but are no longer offered as light state variables.

- One-shot commands such as Identify receive a button instead of an on/off presentation. They therefore no longer compete with the light's actual switch state in native tiles.

- The Bridge online indicator also considers the current MQTT connection and updates in open forms when the connection is lost or restored. Reported version information is retained.
- RAW network maps are stored in the Bridge as JSON text. The previous type error when receiving network-analysis results is resolved; Graphviz and PlantUML outputs remain text.

- Device and Group instances again process availability messages from older Zigbee2MQTT versions as plain text (`online`/`offline`). Invalid-payload checks remain active for other messages.
- Manually added MQTT brokers remain visible in Discovery even when other servers use the same base topic. Duplicates are identified using broker identity and base topic.

- Delayed MQTT responses with a different transaction ID no longer complete newer requests. Responses without an ID are accepted only for an unambiguously matching pending request.
- Device and Group instances discard scalar and malformed JSON payloads without a TypeError. Empty availability messages remain supported.
- Network Map accepts only replies matching the transaction ID of the active RAW scan. Retained replies can no longer end the scan or replace the stored topology, even when the ID matches.
- Discovery matches existing configurators using both base topic and MQTT connection. Identical base topics on different servers are no longer confused.

- Both Symcon extensions have been updated to version 6.07. Invalid JSON requests are discarded safely; device and group requests work with multi-level MQTT base topics. Extension updates continue to be initiated manually.

- Interrupted migrations restore the previous MQTT processing state. Old exposes files remain available as a recovery source; invalid legacy data cause an explicit migration failure.
- MQTT requests wait within their timeout when the transaction lock is temporarily occupied. Completed responses are retrieved atomically; expired transactions are cleared during the next successful access.

- Group management uses the matching Bridge's existing cache for devices and endpoints. This removes repeated full-device queries and their timeouts when opening and using the form.

- A temporarily occupied MQTT transaction lock no longer causes a fatal failure of a request or form action. Existing transaction data remain protected.
- When extension installation cannot be confirmed, the Bridge error message includes guidance for checking the connection and version information.

## Known limitations

- Classic WebFront may display new native presentations correctly only after the browser page is reloaded. On Symcon 9.1, the behavior was reproduced independently of the module; a user report exists for Symcon 9.0. Tile visualization is unaffected.
- There is no automatic downgrade path to 5.x. In particular, review scripts that depend on profile names and references to the previous identify variable after upgrading.

Earlier development states and older 5.x entries: [Historical change notes](docs/CHANGELOG_HISTORY.md) (German). The technical comparison against the last beta is recorded in the [documentation and migration verification](docs/VERIFICATION.md).
