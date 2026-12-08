# Zigbee2MQTT FP400 Zone Editor

[Deutsch](README.md)

Edit up to eight Aqara FP400 native zones on a 16 × 20 grid of 50 cm cells. The editor requires Symcon 9.1 and a Zigbee2MQTT release with FP400 native zone support, such as 2.14.4.

## Setup

1. Add a **Zigbee2MQTT FP400 Zone Editor** instance and select the existing Zigbee2MQTT device instance for the FP400.
2. Optionally select a floor plan from Symcon media. Use a PNG or JPEG up to 4 MiB and 4096 pixels per side.
3. Open the instance in the **tile visualization** and switch to full screen. Select **Read zones** to load the zones reported by the sensor.

## Calibrate the floor plan

Select **Calibrate floor plan**. Mark two points a known distance apart, then mark the sensor position and a point directly in front of the sensor. Enter the distance between the first two points in metres and save. Symcon stores the alignment for the selected device and media object. Recalibrate after replacing the image or moving the sensor.

## Edit a zone

Select an existing zone or a free slot. Drag a rectangle or mark individual cells. Starting a drag on a selected cell removes cells. Use the arrow keys and Enter to toggle individual cells with the keyboard.

An optional zone name is stored in this editor instance. **Send to sensor** writes the zone mask and its enabled state. The editor asks for confirmation before removing a zone. The operation stays unconfirmed until Zigbee2MQTT reports a matching zone state. Read the zones again before retrying a write.

Ember coordinators can truncate the zone list when the sensor has two or more zones. The editor may be unable to load the full state or confirm a write in that case. [Zigbee2MQTT converter](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13890)
