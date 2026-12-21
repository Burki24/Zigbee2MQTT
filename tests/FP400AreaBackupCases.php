<?php

declare(strict_types=1);

trait FP400AreaBackupCases
{
    public function testAreaBackupImportRequiresExactlyThreeCompleteMasksInVersionTwo(): void
    {
        $legacy = $this->backupDocument();
        $data = ['version' => 2, 'areas' => $this->areaMasks()] + $legacy;
        $data['areas']['edge_mask_hex'] = str_repeat('Af', 40);
        $invalid = [
            ['version' => 1], ['version' => 3], ['areas' => []],
            ['areas' => array_slice($data['areas'], 0, 2)],
            ['areas' => $data['areas'] + ['unknown' => str_repeat('0', 80)]],
            ['areas' => ['edge_mask_hex' => null] + $data['areas']],
            ['areas' => ['interference_mask_hex' => str_repeat('0', 79)] + $data['areas']],
            ['areas' => ['entry_exit_mask_hex' => str_repeat('z', 80)] + $data['areas']]
        ];
        foreach ($invalid as $changes) {
            $content = $this->backupJson($changes + $data);
            $this->assertSame('backup_invalid', $this->backupAction('PreviewNativeZoneImport', ['content' => $content])['status']);
        }
        $content = $this->backupJson($data);
        $duplicate = str_replace('"edge_mask_hex":', '"edge_mask_hex":"abc","edge_mask_hex":', $content);
        $this->assertSame('backup_invalid', $this->backupAction('PreviewNativeZoneImport', ['content' => $duplicate])['status']);
        $preview = $this->backupAction('PreviewNativeZoneImport', ['content' => $content]);
        $this->assertSame('import_ready', $preview['status']);
        $this->assertSame(2, $preview['preview']['version']);
        $this->assertSame($data['areas'], $preview['preview']['areas']);
        $this->assertSame('backup_imported', $this->backupAction('ImportNativeZoneBackup', ['token' => $preview['preview']['token']])['status']);
        $row = $this->backupAction('ListNativeZoneBackups')['items'][0];
        $this->assertSame(2, $row['version']);
        $this->assertSame('unavailable', $this->backupAction('CompareNativeZoneBackup', $row)['status']);
        $this->assertSame([], $this->gateway->publications);
    }

    public function testAreaBackupUsesOnlyTheDirectSnapshotAndKeepsVersionOneAvailable(): void
    {
        $this->enableAreas();
        mkdir($this->editor->backupRoot, 0700);
        $areas = ['entry_exit_mask_hex' => str_repeat('ab', 40)] + $this->areaMasks();
        $this->assertTrue($this->backupAction('PreviewNativeZoneBackup', ['areas' => true])['pending']);
        $preview = $this->replyAreas([], array_reverse($areas, true));
        $this->assertSame('backup_ready', $preview['status']);
        $this->assertSame(2, $preview['backup']['version']);
        $this->assertEquals($areas, $preview['backup']['areas']);
        $this->publishReport($this->areaMasks());
        $save = ['token' => $preview['backup']['token'], 'areas' => $this->areaMasks(), 'confirmEmpty' => true];
        $this->assertSame('backup_saved', $this->backupAction('SaveNativeZoneBackup', $save)['status']);
        $row = $this->backupAction('ListNativeZoneBackups')['items'][0];
        $export = $this->backupAction('ExportNativeZoneBackup', $row);
        $data = json_decode($export['content'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $data['version']);
        $this->assertEquals($areas, $data['areas']);
        $this->assertSame([], $data['zones']);
        $legacy = $this->previewBackup([]);
        $this->assertSame('backup_ready', $legacy['status']);
        $this->assertArrayNotHasKey('areas', $legacy['backup']);
        $this->assertSame('backup_saved', $this->backupAction('SaveNativeZoneBackup', ['token' => $legacy['backup']['token'], 'confirmEmpty' => true])['status']);
        $this->assertEqualsCanonicalizing([1, 2], array_column($this->backupAction('ListNativeZoneBackups')['items'], 'version'));
    }

    public function testAreaComparisonRejectsReplacedMasksEvenWhenTheZoneRevisionStillMatches(): void
    {
        $this->enableAreas();
        $data = ['version' => 2, 'areas' => $this->areaMasks()] + $this->backupDocument();
        $target = $this->comparisonTarget($data);
        $this->assertSame('comparison_pending', $this->backupAction('CompareNativeZoneBackup', $target)['status']);
        $id = $this->device->GetFP400ZoneState()['pending']['id'];
        $this->publishReport([
            'transaction'  => $id,
            'ieee_address' => self::IEEE,
            'status'       => 'ok',
            'native_zones' => [],
            'areas'        => $this->areaMasks()
        ], self::DIRECT_RESPONSE);
        $state = $this->device->GetFP400ZoneState();
        $state['result']['areas']['edge_mask_hex'] = str_repeat('f0', 40);
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($state, JSON_THROW_ON_ERROR));
        $this->assertSame('invalid_areas', $this->backupAction('CheckZoneCommand')['status']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testAreaRestoreUsesOnlySelectedServerMasksAndRequiresDirectVerification(): void
    {
        $current = $this->areaMasks();
        $saved = ['entry_exit_mask_hex' => str_repeat('ab', 40), 'edge_mask_hex' => str_repeat('f0', 40)] + $current;
        $selection = $this->areaRestoreSelection($saved, $current, ['entry_exit_mask_hex']);
        $selection['areas'] = $current;
        $this->assertSame('preflight', $this->backupAction('RestoreNativeZones', $selection)['phase']);
        $this->assertSame('writing', $this->replyAreas([], $current)['phase']);
        $this->assertLastPublication('/set', ['entry_exit_mask_hex' => $saved['entry_exit_mask_hex']]);
        $current['entry_exit_mask_hex'] = $saved['entry_exit_mask_hex'];
        $this->publishReport($saved);
        $this->backupAction('CheckZoneCommand');
        $reply = $this->replyAreas([], $current);
        $this->assertSame('done', $reply['phase']);
        $this->assertSame(['entry_exit_mask_hex' => 'restored'], $reply['zones']);
        $this->assertCount(3, $this->gateway->publications);
    }

    public function testAreaRestoreConfirmsEachSelectedMaskBeforeWritingTheNextOne(): void
    {
        $current = $this->areaMasks();
        $saved = ['entry_exit_mask_hex' => str_repeat('80', 40), 'interference_mask_hex' => str_repeat('10', 40),
            'edge_mask_hex'             => str_repeat('02', 40)];
        $request = $this->areaRestoreSelection($saved, $current, array_reverse(array_keys($saved)));
        $this->backupAction('RestoreNativeZones', $request);
        $reply = $this->replyAreas([], $current);
        foreach ($saved as $key => $mask) {
            $this->assertSame('writing', $reply['phase']);
            $this->assertLastPublication('/set', [$key => $mask]);
            $current[$key] = $mask;
            $this->backupAction('CheckZoneCommand');
            $reply = $this->replyAreas([], $current);
        }
        $this->assertSame('done', $reply['phase']);
        $this->assertSame(array_fill_keys(array_keys($saved), 'restored'), $reply['zones']);
        $this->assertCount(7, $this->gateway->publications);
    }

    public function testAreaRestoreRejectsClearingAnAreaWithoutSeparateConfirmation(): void
    {
        $current = ['edge_mask_hex' => str_repeat('ff', 40)] + $this->areaMasks();
        $selection = $this->areaRestoreSelection($this->areaMasks(), $current, ['edge_mask_hex']);
        $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $selection)['status']);
        $this->assertSame([], $this->gateway->publications);
    }

    public function testAreaRestoreStopsWhenAnUnselectedAreaChangesDuringPreflight(): void
    {
        $current = ['edge_mask_hex' => str_repeat('ff', 40)] + $this->areaMasks();
        $selection = $this->areaRestoreSelection($this->areaMasks(), $current, ['edge_mask_hex']);
        $this->assertSame('preflight', $this->backupAction('RestoreNativeZones', $selection + ['confirmClearAreas' => true])['phase']);
        $current['interference_mask_hex'] = str_repeat('01', 40);
        $this->assertSame('refresh', $this->replyAreas([], $current)['error']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testAreaRestoreVerifiesNumberedZonesThenEachAreaAndStopsOnUnexpectedChanges(): void
    {
        $this->enableAreas();
        $current = $this->areaMasks();
        $saved = ['entry_exit_mask_hex' => str_repeat('af', 40), 'edge_mask_hex' => str_repeat('01', 40)] + $current;
        $data = ['version' => 2, 'areas' => array_reverse($saved, true)] + $this->backupDocument();
        $this->backupAction('CompareNativeZoneBackup', $this->comparisonTarget($data));
        $comparison = $this->replyAreas([], $current)['comparison'];
        $this->assertSame([2, 'entry_exit_mask_hex', 'interference_mask_hex', 'edge_mask_hex'], array_column($comparison['rows'], 'zone_id'));
        $reply = $this->backupAction('RestoreNativeZones', [
            'confirmed' => true, 'token' => $comparison['token'], 'labels' => true, 'zones' => ['edge_mask_hex', 2, 'entry_exit_mask_hex']
        ]);
        $this->assertSame('preflight', $reply['phase']);
        $this->assertSame('writing', $this->replyAreas([], $current)['phase']);
        $zone = \Zigbee2MQTT\FP400Zone::Normalize($data['zones'][0]);
        $this->assertLastPublication('/set', ['native_zone' => $zone]);
        $this->report([$zone]);
        $this->assertSame('checking', $this->backupAction('CheckZoneCommand')['phase']);
        $this->assertSame('writing', $this->replyAreas([$zone], $current)['phase']);
        $this->assertLastPublication('/set', ['entry_exit_mask_hex' => $saved['entry_exit_mask_hex']]);
        $current['entry_exit_mask_hex'] = $saved['entry_exit_mask_hex'];
        $this->backupAction('CheckZoneCommand');
        $reply = $this->replyAreas([], $current);
        $this->assertSame('stopped', $reply['phase']);
        $this->assertSame([2 => 'restored', 'entry_exit_mask_hex' => 'unverified', 'edge_mask_hex' => 'waiting'], $reply['zones']);
        $this->assertSame([2 => 'Desk'], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertCount(6, $this->gateway->publications);
    }

    public function testAreaRestoreSupportsSeveralAreasIncludingAnExplicitClear(): void
    {
        $current = ['edge_mask_hex' => str_repeat('10', 40)] + $this->areaMasks();
        $saved = ['interference_mask_hex' => str_repeat('a1', 40)] + $this->areaMasks();
        $request = $this->areaRestoreSelection($saved, $current, ['edge_mask_hex', 'interference_mask_hex']);
        $this->assertSame('preflight', $this->backupAction('RestoreNativeZones', $request + ['confirmClearAreas' => true])['phase']);
        $this->assertSame('writing', $this->replyAreas([], $current)['phase']);
        $this->assertLastPublication('/set', ['interference_mask_hex' => $saved['interference_mask_hex']]);
        $current['interference_mask_hex'] = $saved['interference_mask_hex'];
        $this->backupAction('CheckZoneCommand');
        $this->assertSame('writing', $this->replyAreas([], $current)['phase']);
        $this->assertLastPublication('/set', ['edge_mask_hex' => str_repeat('0', 80)]);
        $this->backupAction('CheckZoneCommand');
        $this->assertSame('done', $this->replyAreas([], $saved)['phase']);
        $this->assertCount(5, $this->gateway->publications);
    }

    public function testAreaRestoreCannotInjectAnAreaIntoALegacySelection(): void
    {
        $this->enableAreas();
        $selection = $this->restoreSelection($this->backupDocument(), [], ['edge_mask_hex']);
        $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $selection)['status']);
        $this->assertSame([], $this->gateway->publications);
    }

    private function areaRestoreSelection(array $saved, array $current, array $selection): array
    {
        $this->enableAreas();
        $data = ['version' => 2, 'areas' => $saved, 'zones' => []] + $this->backupDocument();
        $target = $this->comparisonTarget($data);
        $this->assertSame('comparison_pending', $this->backupAction('CompareNativeZoneBackup', $target)['status']);
        $comparison = $this->replyAreas([], $current)['comparison'];
        $this->assertCount(3, $comparison['rows']);
        foreach ($comparison['rows'] as $row) {
            $key = $row['zone_id'];
            $this->assertSame(['mask_hex' => $saved[$key]], $row['saved']);
            $this->assertSame(['mask_hex' => $current[$key]], $row['current']);
            $this->assertSame($saved[$key] === $current[$key] ? [] : ['mask'], $row['changes']);
        }
        $this->gateway->publications = [];
        return ['requestId' => 'area-restore', 'token' => $comparison['token'], 'confirmed' => true, 'labels' => false, 'zones' => $selection];
    }
}
