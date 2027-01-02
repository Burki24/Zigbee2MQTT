[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT Network Map

Analyzes Zigbee devices, directed links, routing tables and scan failures. The latest accepted result is stored locally and displayed in an interactive HTML-SDK tile.

## Requirements and setup

Requires Symcon 9.1 or newer, a working Zigbee2MQTT installation and its reachable Symcon MQTT Client or MQTT Server. Install as part of the [library](../README.en.md).

1. Create a **Zigbee2MQTT Network Map** instance.
2. Select the same MQTT parent as the matching Zigbee2MQTT Bridge.
3. Enter the Zigbee2MQTT installation's base topic.
4. Optionally set the LQI warning threshold and initial layout.
5. Start a network analysis.

The warning threshold marks links as weak; it does not change radio behavior. Initial layout/label settings apply when opening the tile. Changes made inside an open tile affect only that view, not saved instance settings.

## Network analysis

- **Analyze links** requests LQI/neighborhood data without routing tables.
- **Analyze links and routes** also reads the routers' routing tables and requires confirmation in the form.

![Confirmation for a full analysis](imgs/vollstaendige-netzwerkanalyse.png)

Scanning queries reachable routers sequentially and increases Zigbee traffic. Run a full route scan only when needed. It can take 20 minutes or more on large networks and affect normal communication. A roughly 100-device/69-router example took about four minutes without routes and 18 minutes with routes; these are examples, not time limits.

Scanning is asynchronous; Symcon does not block while waiting and the form shows elapsed time. A second scan cannot start while one is running. **Reset scan status** resets only Symcon's local state, not an already running Zigbee2MQTT scan.

With QoS 1 or 2 and an MQTT 5 Client that supports per-publication confirmations, the scan status shows broker acceptance with its reason code. A rejection or no matching subscribers ends the local wait on the next status refresh. The last saved topology remains available. The new scan finishes when Zigbee2MQTT returns the matching topology.

When Zigbee2MQTT reports the same link multiple times with identical data, the module stores it once. The scan status shows how many duplicate entries were skipped. The map may be incomplete if, for example, a device returned part of its neighbor table more than once. In this case the RAW export includes the number of skipped entries in `duplicate_links`. Opposite directions remain separate.

If entries for the same direction disagree on link quality, routes or any other field, the previous map remains available. The same applies to a scan type mismatch, missing lists, invalid entries or duplicate devices. You can start a new scan after an error.

An explicitly empty link list is valid and replaces the previous links. Entry counts cannot establish whether Zigbee2MQTT captured every neighbor and route. The map still shows reported query failures.

## Diagnostic views

The form lists devices (type, model, network/IEEE address, last seen and scan status), directed links (LQI, relationship, depth and associated route count), routing entries (destination, next hop, status) and failed LQI/routing queries.

Select a row under **Devices** to see its incoming and outgoing connections from the last scan directly below the device list. Selecting a device does not start a scan. Select the device again when a new scan result arrives.

**Open selected device** opens the device configuration when exactly one device instance matches the IEEE address on the same MQTT splitter and base topic.

Select a row under **Connections for \<device name\>** or in the **Connections** overview to see the cached routing entries for that direction. The details show the router, destination, next hop, and status. If there are no cached routing entries for the selected link, the form shows a message. Selecting another device clears the device route details.

On Zigbee2MQTT 2.7.0 or later, **Refresh routes for this connection** reads the routing table of the router or coordinator in the **Target** column. It uses the network addresses from the stored topology. Symcon keeps only entries whose next hop matches the **Source** and shows the refresh time in the route details. Use **Analyze connections** to update the link if a network address has changed.

The coordinator sends the Zigbee request to the selected target. Some routers answer neighbor table queries (LQI) but do not respond to the separate routing table query.

LQI is directional; outgoing and incoming values can differ. A low LQI, a missing edge or one failed query is a diagnostic hint, not proof that a device is broken or offline. Only responses matching the current scan transaction are accepted; old or unsolicited responses do not replace the current result.

## Interactive tile

![Network map tile](imgs/netzwerkkarte-kachel.png)

Coordinator, routers and end devices use distinct styling. Click a node for details, drag it, zoom, fit the graph, search by name/model/type/IEEE or network address, focus the selected node's immediate neighbors, and toggle labels. The tile never starts a network scan by itself.

| Control | Behavior |
| --- | --- |
| Fit | Centers the visible nodes/edges and fits them to the tile area. |
| Weak LQI | Displays only links below the configured warning threshold. |
| Routes | Displays links with stored routing entries. |
| View | Opens layout, search, neighborhood focus and label controls. |

### Layouts and search

![Initial view configuration](imgs/ansicht-konfiguration.png)

| Layout | Use |
| --- | --- |
| Overview | Rings for coordinator, routers and end devices; a useful starting point for large networks. |
| Hierarchy | Layered layout for smaller networks or route analysis. |
| Circle | Evenly distributes visible nodes on a circle. |
| Grid | Regular grid, useful for dense views. |
| Network structure | Cytoscape's connection-driven layout; may require more space on large networks. |

**Find device** searches the known identifiers. **Neighborhood** limits the view to the selected node and direct neighbors; **Show all** removes that restriction. Default layout and label visibility are saved in the instance configuration; tile controls are temporary.

### Expand the network map

The tile's maximize arrow opens the interactive map in Symcon's expanded view.

### Route view and details

![Route view](imgs/routing-ansicht.png)

| Marker | Meaning |
| --- | --- |
| Red node | Coordinator. |
| Blue node | Router. |
| Turquoise node | End device. |
| Green arrow | Directed link with at least one route entry. |
| Orange border | At least one query failed for that device in the last scan. |
| Contrasting border | Selected device. |

The arrow follows source-to-target direction in Zigbee2MQTT's topology data. It does not show the guaranteed real-time path of every Zigbee packet. Routes change and scans can be incomplete.

Click a device for its friendly name/IEEE, type/model and failed queries. `Scan error: routingTable` means the routing table could not be read during that scan, for example because of timeout, temporary communication problems or unsupported/unanswered requests. It does not by itself mean the router is offline or faulty. A later scan may produce a different result. Click empty graph space to close details.

The graph uses locally bundled [Cytoscape.js](https://js.cytoscape.org/) under the [MIT license](assets/CYTOSCAPE-LICENSE.txt); no external web assets are loaded for the graph.

## Exports

The stored RAW analysis can be exported locally as JSON, Graphviz DOT or PlantUML without an additional scan. Export files are timestamped and written under `user/IPSZigbee2MQTT/networkmaps` on the Symcon server, avoiding the limited script output/download buffer for large networks. JSON is useful for analysis; DOT and PlantUML can be rendered in external tools.

The three files share one snapshot and a timestamp with a random suffix. Use the complete common filename stem to identify a set. Scripts that construct a filename from the time alone need to take the suffix into account. The JSON file appears last. If a write fails, the module removes files from that attempt. Existing exports remain in place.

**Choosing an export method**

- For small maps, use the direct JSON result. Check for an empty string before decoding. A map with no stored data returns `[]`.
- For large maps in a local script, use `Z2M_CreateNetworkMapRawFile`. It returns an absolute JSON file path under `IPSZigbee2MQTT/networkmaps` in the Symcon data directory, outside the web server's `user` folder. Read the file locally and delete it when you no longer need it. Keep map files private because they contain device names, network addresses and links.
- For remote access, use the block transfer below. It works without file system access on the server. No export starts a scan or sends MQTT commands.

## PHP functions

| Signature | Behavior |
| --- | --- |
| `bool Z2M_StartNetworkScan(int $InstanceID, bool $IncludeRoutes)` | Starts an asynchronous RAW scan, optionally including routing tables. |
| `bool Z2M_ResetNetworkScanStatus(int $InstanceID)` | Resets local scan status only. |
| `string Z2M_ExportNetworkMapRaw(int $InstanceID)` | Returns the stored topology as JSON or an empty string with a notice if the output is too large. |
| `string Z2M_ExportNetworkMapGraphviz(int $InstanceID)` | Generates DOT from the stored topology. |
| `string Z2M_ExportNetworkMapPlantUML(int $InstanceID)` | Generates PlantUML from the stored topology. |
| `string Z2M_CreateNetworkMapExportFiles(int $InstanceID)` | Writes the three export files; returns the directory path, or an empty string on failure. |
| `string Z2M_CreateNetworkMapRawFile(int $InstanceID)` | Creates only the full JSON file. Returns its path or an empty string on failure. |
| `array Z2M_BeginNetworkMapExport(int $InstanceID)` | Starts a temporary snapshot and returns metadata. |
| `array Z2M_ReadNetworkMapExportChunk(int $InstanceID, string $ExportID, int $Index)` | Returns one block, numbered from zero. |
| `bool Z2M_EndNetworkMapExport(int $InstanceID, string $ExportID)` | Deletes the temporary copy. Returns false if the ID is unknown, expired or cannot be released. |

Use the Network Map instance ID. `Z2M_StartNetworkScan` returns `true` on local handoff to MQTT at `bridge/request/networkmap`. A scan or route refresh already in progress, lock acquisition failure or a detected send failure returns `false`. `Z2M_ResetNetworkScanStatus` returns `true` on local reset or `false` if it cannot acquire the lock. A scan already started in Zigbee2MQTT can continue. Exports use the stored topology.

**Direct return limit.** The module keeps the existing formatting when it fits. If needed, it removes indentation and line breaks while preserving the data. The module reserves up to 4 KiB of the Symcon output limit. If compact JSON is still too large, the function issues a notice and returns `''`. For large maps use a file or blocks from the start. Printing the reassembled JSON from a script can exceed the same limit again.

**Block transfer.** On success, `status` is `ok`. Start returns `export_id`, `size` in bytes, `chunk_size` up to 65,536 bytes, `chunks`, `encoding` (`base64`), `sha256` for the whole file and `expires_at` as a Unix timestamp. Read returns `index` and `data`. Decode each block separately before joining the bytes. Blocks may be reread. The timer removes expired copies automatically. Each instance allows four concurrent transfers. IDs expire after five minutes or a kernel restart. A new scan does not change an existing copy.

A failed start or read returns a status such as `busy` (retry later), `output_limit` (use a file), `invalid_index` (check the block number), `not_found` (check instance and ID or start over) or `io_error` (check storage and permissions). Always release the ID after use. This example keeps the decoded bytes in memory. Large clients can instead write the bytes to a local file while calculating the checksum.

```php
$transfer = Z2M_BeginNetworkMapExport($InstanceID);
if ($transfer['status'] !== 'ok') {
    throw new RuntimeException($transfer['status']);
}

$id = $transfer['export_id'];
try {
    $json = '';
    for ($i = 0; $i < $transfer['chunks']; ++$i) {
        $part = Z2M_ReadNetworkMapExportChunk($InstanceID, $id, $i);
        if ($part['status'] !== 'ok' || $part['index'] !== $i) {
            throw new RuntimeException('Invalid export block');
        }
        $bytes = base64_decode($part['data'], true);
        if ($bytes === false) {
            throw new RuntimeException('Invalid Base64');
        }
        $json .= $bytes;
    }
    if (strlen($json) !== $transfer['size'] || hash('sha256', $json) !== $transfer['sha256']) {
        throw new RuntimeException('Incomplete export');
    }
    $topology = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
} finally {
    Z2M_EndNetworkMapExport($InstanceID, $id);
}
```

**RAW scan replies.** During a scan, the instance checks the scan ID on `bridge/response/networkmap` under the current base topic as an integer or the same sequence of digits. The instance ignores retained replies even if the ID matches. The scan stays open and the stored topology remains intact. If `Retain` is absent, `false` or `0`, the instance processes the reply as before. Only `status = ok` with `data.type = raw` and usable `data.value` replaces the topology. Any other status ends the scan with an error. If no reply arrives, you can reset the local status.

**Interrupted scan.** A lost MQTT connection, a change of base topic or a restart invalidates the pending scan. With a matching Bridge instance, a change of its Zigbee2MQTT session or version also invalidates the scan. The instance reports an error on the next check or reply, even if the broker already accepted the request. The last saved topology remains available. The remote scan may still be running. Wait for it to finish before starting a new scan manually. The module never repeats the scan automatically.

**Refreshing routes for one link.** The form requests individual routing tables through `bridge/request/action` with `action = raw`. Each page requires its own matching string transaction ID on `bridge/response/action`. All pages share a 60-second deadline.

[Library documentation](../README.en.md) · [Changelog](../CHANGELOG.en.md) · [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)
