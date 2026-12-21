# Zigbee2MQTT FP400 Zone Editor

[Deutsch](README.md)

Edit up to eight Aqara FP400 native zones on a 16 × 20 grid of 50 cm cells. The editor requires Symcon 9.1 and a Zigbee2MQTT release with FP400 native zone support, such as 2.14.4.

## Setup

1. Add a **Zigbee2MQTT FP400 Zone Editor** instance and select the existing Zigbee2MQTT device instance for the FP400.
2. Optionally select a floor plan from Symcon media. Use a PNG or JPEG up to 4 MiB and 4096 pixels per side.
3. Open the instance in the **tile visualization** and switch to full screen. Select **Read zones** to load the zones reported by the sensor.

## Position the sensor

Select **Position sensor** in the tile and choose wall or ceiling mounting. The reported mounting mode, wall position and height appear when Zigbee2MQTT provides them. The editor setting applies to the room view. Use the FP400 device instance to edit the sensor settings.

- **With a floor plan**, set the scale by marking two points a known distance apart. With an existing calibration, you can move the sensor and keep the scale.
- **Without a floor plan**, enter the room width and depth in metres to draw on a scaled room outline.
- **For wall mounting**, mark the sensor on the wall and a point in the direction it faces. **For ceiling mounting**, mark the point directly below the sensor and then the forward axis of its housing as seen from above.

When you reopen **Position sensor**, drag either the **FP400** or **Direction** marker. You can also choose a marker under **Move point** and click its new location. **Angle snapping** aligns the direction to the image axes in 45° or 90° steps.

Select **Save sensor position** to store the position and direction in Symcon. **Room view** overlays the native zones on the floor plan or room outline. **Sensor grid** shows the full native grid. The grid represents the cells addressable by native zones. Existing floor plan calibrations carry over.

Changing the room dimensions updates the grid preview immediately. Each cell represents 50 cm. Room view clips the overlay and editing to the room outline or floor plan image. Use the full sensor grid to inspect existing zone cells outside that view.

## Edit a zone

Select an existing zone or a free slot. Drag a rectangle or mark individual cells. Starting a drag on a selected cell removes cells. Use the arrow keys and Enter to toggle individual cells with the keyboard.

An optional zone name is stored in this editor instance. **Send to sensor** writes the zone mask and its enabled state. The editor asks for confirmation before removing a zone. If the confirmation is delayed after saving or removing a zone, the editor requests the zone list once. If the command times out, select **Read zones** directly in the open tile.

### Device zone validation

The editor accepts the zone list as a whole. Each zone needs a unique integer ID from 1 to 8, an 80-character hexadecimal mask with at least one selected cell and an enabled flag (`true` or `false`). List order and hexadecimal letter case do not matter. An empty list (`[]`) means no zones are configured. An empty object (`{}`) or a malformed zone leaves the last valid list intact.

After you save or remove a zone, the entire reported list must match the expected change. If another zone disappears, for example, the command stays pending and the editor keeps the previous names. After a timeout, read the zones again and check the list before retrying.

Content validation alone cannot establish when the sensor sent the list. **Read zones** continues to use the regular MQTT device state. For a response tied to a specific request, use the [direct read through the device instance](../Device/README.en.md#read-fp400-device-zones-directly).

## View zones and areas together

Depending on device support, **Views** offers two overviews.

- **Zones + areas** shows the numbered device zones and all three area masks from the last combined direct read. Select **Read zones and areas** to refresh both through Symcon Extension 6.19 or later. If no matching reading is available, the overview stays empty until you read them together. See [Edit area masks](#edit-area-masks) for requirements.
- **Software zones + areas** shows only software zones and the three area masks. If needed, select **Read masks** and then **Read software zones**. This view needs valid masks and remains available when device zones have been refreshed separately.

Both views work as follows.

- Switch between the room view and the sensor grid. Select a zone or area in the legend to hide or show that layer. A check mark identifies visible layers. Reopening the overview shows all layers.
- Colours and numbers identify device zones. Inactive zones have dashed outlines. Arrows mark entries and exits, dots mark interference sources and crosses mark excluded cells. Multiple symbols in a cell indicate an overlap. Cell counts cover the full grid.
- The editor places each zone number as close as possible to the centre of the visible zone, avoiding visible area masks, the sensor marker and other numbers. It reduces the font size when space is limited. If the number still does not fit entirely inside the zone, it remains available in the legend.
- If your device supports [software zones](#software-zones), the overview shows the rectangles last read from Zigbee2MQTT as **S1**, **S2** and so on. Select **Read software zones** to refresh them separately. As in **Software zones** mode, Symcon may create missing occupancy and count variables during this read. If the read fails, the rectangles stay hidden until a successful read. The other layers remain visible.
- **Orange hatching** shows where visible zones overlap an **interference source**. **Red hatching** marks the part of a zone inside the **excluded boundary**. The lines cross where both masks overlap the same part of a zone. Software zones use their exact centimetre coordinates. A shared edge alone does not count as an overlap.
- Hide a mask to remove its hatching. The legend shows only the patterns that apply to the visible zones and masks.
- Both overviews are read-only. Toggling layers sends no commands. Hatching has no effect on zone definitions or detection. Select **Views → Configuration view** to return to the previous **Zone type**. Depending on the device, you can choose **Device zones**, **Area masks** or **Software zones**. Save or discard any open draft before switching views.

## Edit area masks

With **Symcon Extension 6.19 or later** for Zigbee2MQTT 2.x you can draw three additional areas. Confirm the extension update in the associated bridge. The device instance needs its IEEE address, native zones and read/write support for all three masks. If **Area masks** is missing from **Zone type**, check the [FP400 features in Zigbee2MQTT](https://www.zigbee2mqtt.io/devices/FP400.html) and refresh the device information in Symcon.

| Area | Effect of marked cells |
|---|---|
| Entry and exit | The sensor detects people entering or leaving the room faster. |
| Interference sources | The sensor ignores movement such as curtains blowing in the wind. |
| Excluded boundary | **Mark the area outside the monitored space.** Marked cells are excluded from detection. Marking the entire grid excludes the entire area. |

1. Select **Area masks** and **Read masks**. The editor reads the zones and all three masks directly from the sensor. Masks use none of the eight numbered zone slots.
2. Select a mask and draw in the room view or sensor grid. **Show other masks** overlays the other areas for reference. Colours, symbols and cell counts identify each area. Only the selected mask is edited.
3. Check the full sensor grid before saving. **Clear mask** removes all marked cells in the draft of the selected mask, including cells outside the room view. **Discard draft** returns to the last read state.
4. Select **Send to sensor** and confirm. Clearing a mask completely requires separate confirmation. This removes its special treatment.

The editor reads the masks again before writing and stops if they have changed. After writing, it checks all three masks and the numbered zones directly on the device. Each read may take up to 15 seconds. Avoid simultaneous edits in another editor. If confirmation is missing, the change may already be in effect. Discard the draft and read the masks again before retrying.

## Back up device zones manually

**Choose what to include.** Backups default to version 1 as before. For version 2, select **Include all three area masks** under **Backups** before creating the backup. The [area mask requirements](#edit-area-masks) apply. Empty masks are saved too. Missing masks stop the backup. Earlier module releases can only open version 1.

Backups require Zigbee2MQTT 2.x, Symcon Extension **6.14** or later and a device instance with its IEEE address configured. The Bridge displays the installed extension version.

The editor checks the complete zone list against the revision supplied by the device instance. The order of fields within each zone does not matter. Existing version 1 backup files remain compatible.

1. Select **Device zones**. Save or discard any draft and wait for pending zone commands to finish.
2. Open **Backups** and select **Create new backup**. The editor requests zones directly from the FP400. An invalid list or 15 seconds without a matching response prevents the backup.
3. Review each zone number, name, enabled state and cell count. An empty list requires separate confirmation. You can add a single-line comment of up to 200 characters.
4. Select **Save backup**. The editor confirms success after reading the new file back and verifying its SHA-256 checksum. Closing the dialog before saving creates no file.

Each backup gets its own JSON file in the private Symcon data directory under `IPSZigbee2MQTT/fp400/<IEEE address>/`. Earlier files remain available even if you delete the editor instance. Files contain full masks, enabled states and labels saved in the editor, plus the time, comment, model, IEEE address, device name and available firmware, mounting and orientation information. Only the zone list comes from the direct read. Symcon supplies the other details.

Backups exclude software zones, occupancy data, floor plans and calibration. Creating a backup does not write to the sensor.

## Manage backups

Open **Device zones → Backups** to see the selected FP400’s backups with dates, zone counts and comments. The newest backup appears first. Each page holds ten files. Use **Refresh list** to see changes made in other editor instances. Opening the list does not query the sensor.

- **Export JSON** downloads the selected backup. Store the file securely because it contains the IEEE address, device name and zone data.
- **Import backup** opens the file picker. Choose an unmodified version 1 or 2 FP400 JSON backup of up to 32 KiB. Review the device, time, comment and zones, then select **Confirm import**. The editor checks the format, checksum and every zone. It creates a new file and skips backups with a checksum already present.
- **Delete backup** shows the selected backup for review. Only **Delete permanently** removes that file. If the file changed after selection, refresh the list and review it again. The editor marks damaged files and prevents their export.

An empty list and a backup from another FP400 each require separate confirmation. The editor stores a copy for the selected FP400 and preserves the original device identity in the file. The list marks such entries as **Other FP400**. Importing leaves both sensor zones and editor labels unchanged. Import and export require a view that supports file selection and downloads.

## Compare a backup with the sensor

1. Save or discard any draft. Under **Device zones → Backups**, choose a backup and select **Compare**.
2. The editor checks the file and reads the zones directly from the FP400 through Symcon Extension 6.14 or later. It accepts only the reply to that request. If no matching reply arrives within 15 seconds or the file changes during the read, the editor shows no comparison.
3. Review the name, enabled state and cell count for each zone ID. The **Result** column lists all differences. Masks can differ even when cell counts match. Current names come from this editor instance. The sensor stores masks and enabled states.
4. Choose a result to inspect the zone on the 16 × 20 grid. **Compare again** starts a fresh direct read and clears the selection.

| Marker | Meaning during a restore |
|---|---|
| Green • | Cell in both masks |
| Blue + | Cell from the backup would be added |
| Red − | Cell would be removed from the existing zone |
| Light grey | Cell outside both masks |
| Dark grey ◆ | The entire zone exists only on the sensor and stays intact |

The comparison shows the backup and read times. It warns if the IEEE address, mounting or direction differs. Mounting information comes from the last known device state and the placement saved in the editor. Missing details appear separately.

No zones are selected initially. **Select missing zones** marks zones that exist only in the backup. **Select all differences** also includes changes to masks, enabled states and names. Identical zones and sensor-only zones cannot be selected. The comparison leaves the sensor and backup unchanged.

For version 2, the editor also compares all three area masks using Extension 6.19 or later and shows differences on the same grid. Select each desired mask individually. Bulk selection only covers numbered zones. Adding a marked cell to the boundary excludes that cell from detection.

## Restore selected device zones

Version 1 leaves all area masks unchanged. With version 2, individually selected masks follow the numbered zones. Confirm clearing separately if the saved mask is empty. The editor checks the other masks after each step. Stopping a restore leaves completed steps in place.

1. Compare the backup with the sensor. Select the zones you want to restore and choose **Review selected zones**.
2. Check the target device, backup time, zone numbers and counts of new zones, masks to overwrite and enabled states to change. Confirm each warning about another FP400 or different mounting or direction separately. The editor does not rotate masks.
3. **Restore zone names** is selected by default. Review each old and new name. The editor may still have a local name for a zone missing from the sensor. An empty name in the backup clears that name. Disable this option to keep local names. This excludes zones where only the name differs.
4. Choose **Restore now**. Until then, **Cancel** returns to the selection. Follow the progress of each zone in the dialog.

The editor checks the backup and reads the full zone list directly from the FP400 again before writing. If the state still matches the comparison, it sends the selected zones one at a time in ascending order. It never deletes a zone. For name-only changes, it updates the local name after verification without writing to the sensor.

If a write has no matching report after five seconds, the editor requests one via `/get` once. After a matching report it verifies the entire expected list directly on the sensor through the Symcon Extension before updating the name and continuing. The last direct check also serves as the final comparison.

A mismatch or 15 seconds without a matching response to a command stops the restore. Previous changes remain in place. An unconfirmed write may already have reached the sensor. Use **Compare again** to see the current state and select only the remaining differences. A restore does not resume automatically after a restart.

### If the restore stops

- **Name not verified** means the editor could not verify the saved name. The sensor zone may already be correct. If only the name differs in the next comparison, you can restore it without resending the mask.
- If another zone command intervened or local names changed, check for edits in other open views before comparing again.
- After 20 seconds without a progress update, the tile requests only the command status. The editor temporarily retains its most recent completion report. If the status request also fails, the restore may still be running. Check the sensor before retrying.

## Software zones

The **Software zones** mode appears when the FP400 converter advertises the `software_zones` device option, available from converter 26.141.0. After updating Zigbee2MQTT, refresh the device information if Symcon has yet to discover the option.

Select **Software zones** and **Read zones**. Draw a rectangle along the sensor axes on the calibrated floor plan or room sketch. You can also enter the four bounds directly in centimetres. X runs sideways with negative values on the sensor's left. Y runs forward. **Save in Zigbee2MQTT** writes the list through the matching Bridge. Occupancy and target counts come from the FP400's position reports.

The order of the list determines the software zone numbers. Before removing a zone, the tile shows which zones will move and any direct references to the affected variables in Symcon events, flow scripts and PHP scripts. Review the listed references before confirming the removal. On affected Ember coordinators, the extension below can also be necessary to receive complete position reports.

## After a power outage

When the FP400 announces itself on the Zigbee network, [converter 26.143.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.143.0/src/lib/lumi.ts#L2475-L2620) attempts to write back up to twelve settings and the absence timeout (`absence_timeout`) from the device state in Zigbee2MQTT. These include mounting, people counting and room sensitivity. The values available in Zigbee2MQTT at the time of the announcement determine what can be restored.

1. Check the reported mounting under **Position sensor**. Symcon stores the local placement, calibration and zone names separately from the device settings.
2. Under **Device zones**, select **Read zones** before editing. The editor may still show the last reported list. Automatic recovery excludes native zones and the entry/exit, interference and monitoring masks. Symcon does not automatically send old zones back to the sensor. A saved name alone contains no zone mask.
3. Check **Software zones** separately using **Read zones**. Zigbee2MQTT stores the rectangles in the `software_zones` device option.

## Workaround for Ember coordinators

On affected Ember coordinators, the FP400 response can be incomplete when the sensor has two or more zones. This can prevent the editor from reading the full zone list or confirming a change. The external Zigbee2MQTT extension `ember_fragments.mjs` reassembles incoming Zigbee APS fragments. [Ember issue report](https://github.com/Koenkk/zigbee-herdsman/issues/1886)

1. Save [`ember_fragments.mjs`](https://github.com/errieman/zigbee2mqtt-aqara-fp400/blob/main/external_extensions/ember_fragments.mjs) in the `external_extensions` folder inside the Zigbee2MQTT data directory. The built-in FP400 converter is sufficient when Zigbee2MQTT already exposes `native_zones`.
2. If needed, set `advanced.enable_external_js` to `true` and restart Zigbee2MQTT. [Zigbee2MQTT guide to external extensions](https://www.zigbee2mqtt.io/advanced/more/external_extensions.html)
3. Check the Zigbee2MQTT log for `z2m:ember-fragments: Reassembling incoming APS fragments`. Then select **Read zones** in the editor and verify that all configured zones appear.

### Live test with four zones

On December 8, 2026, four zones were created in the editor and sent to the FP400 using Ember with the extension loaded. Zigbee2MQTT confirmed the zone state and reported all four zones under `native_zones` with IDs 1 through 4, each enabled and with a complete mask. The editor showed the washbasin, toilet, shower and bathtub zones.
