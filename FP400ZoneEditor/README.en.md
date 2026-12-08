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

An optional zone name is stored in this editor instance. **Send to sensor** writes the zone mask and its enabled state. The editor asks for confirmation before removing a zone. The operation stays unconfirmed until Zigbee2MQTT reports a matching zone state. Read the zones again before retrying a write.

Ember coordinators can truncate the zone list when the sensor has two or more zones. The editor may be unable to load the full state or confirm a write in that case. [Zigbee2MQTT converter](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13890)
