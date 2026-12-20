<?php

declare(strict_types=1);

/**
 * SureFlap Connect – Sure Petcare cloud (SureFlap / Pet Door / Microchip Cat Flap Connect, Hub, Feeder, Felaqua).
 *
 * Cloud API (inofficial, used by the Sure Petcare web app):
 *  - POST /api/auth/login {email_address, password, device_id} -> data.token (Bearer)
 *  - GET  /api/me/start                                       -> households, devices (control, status, tags), pets (position)
 *  - GET  /api/v2/report/household/{hh}/pet/{pet}/aggregate   -> movement datapoints (outings with from/to/duration)
 *  - PUT  /api/device/{id}/control {"locking": 0..3}          (lock mode)
 *  - PUT  /api/device/{id}/control/async {"led_mode"} / {"curfew": [...]}  (curfew times in UTC "HH:MM")
 *  - PUT  /api/v2/device/{id}/tag/async [{"tag_id","request_action":0,"profile":2|3}]  (outdoor / indoor pet)
 *  - POST /api/pet/{id}/position {"where": 1|2, "since"}      (set location of a pet)
 */
class SureFlapConnect extends IPSModule
{
    private const STATUS_NO_CREDENTIALS = 201;
    private const STATUS_LOGIN_FAILED = 202;
    private const STATUS_CONNECTION = 203;

    private const LEGACY_MODULE = '{FA56C456-3167-7242-7CD3-4969ED5A3F3F}';

    private const PRODUCT_HUB = 1;
    private const PRODUCT_PET_DOOR = 3;
    private const PRODUCT_FEEDER = 4;
    private const PRODUCT_CAT_FLAP = 6;
    private const PRODUCT_FELAQUA = 8;
    private const PRODUCTS = [1 => 'Hub', 2 => 'Repeater', 3 => 'Pet Door Connect', 4 => 'Feeder Connect', 5 => 'Programmer',
        6                       => 'Microchip Cat Flap Connect', 7 => 'Feeder Lite', 8 => 'Felaqua Connect', 32 => 'Cat Flap'];

    private const LOCK_MODES = [0 => 'Open', 1 => 'Only in (pets stay inside)', 2 => 'Only out (pets stay outside)', 3 => 'Locked'];
    private const LED_MODES = [0 => 'Off', 1 => 'Dimmed', 2 => 'Bright'];
    // module LED value -> API led_mode
    private const LED_API = [0 => 0, 1 => 4, 2 => 1];
    private const PET_MODES = [2 => 'Outdoor pet', 3 => 'Indoor pet (stays inside)'];

    private const MAX_BACKOFF = 900;
    private const STALE_MIN = 300;
    private const FAST_POLL = 5;
    private const FAST_POLL_DURATION = 40;
    private const PENDING_HOLD = 60;
    // special lock periods (e.g. New Year's Eve fireworks): default entry, off until the user activates it
    private const SPECIAL_DEFAULT = '[{"Active":false,"Name":"Silvester","Start":"31.12. 18:00","End":"01.01. 01:00","Mode":1}]';

    /** commands sent in the last 60 s that the cloud does not report yet (ident => value, until, since) */
    private array $pending = [];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('ApiHost', 'app-api.production.surehub.io');
        $this->RegisterPropertyInteger('UpdateInterval', 60);
        $this->RegisterPropertyInteger('StatisticsInterval', 300);
        $this->RegisterPropertyFloat('BatteryFull', 6.1);
        $this->RegisterPropertyFloat('BatteryEmpty', 5.1);
        $this->RegisterPropertyInteger('TileTheme', 0);
        $this->RegisterPropertyInteger('LegacyInstance', 0);
        $this->RegisterPropertyBoolean('ShowStatusTile', true);
        $this->RegisterPropertyString('SpecialLocks', self::SPECIAL_DEFAULT);
        $this->RegisterPropertyInteger('SpecialWarning', 60);
        $this->RegisterPropertyInteger('NotifyScript', 0);
        $this->RegisterPropertyString('HiddenPets', '[]');

        $this->RegisterAttributeString('Token', '');
        $this->RegisterAttributeString('ClientId', '');
        $this->RegisterAttributeInteger('HouseholdId', 0);
        $this->RegisterAttributeInteger('Failures', 0);
        $this->RegisterAttributeString('LastError', '');
        $this->RegisterAttributeInteger('LastStatistics', 0);
        $this->RegisterAttributeInteger('FastUntil', 0);
        // compact state for the tile and the statistics (devices, pets, outings of the last 24 h)
        $this->RegisterAttributeString('State', '{}');
        $this->RegisterAttributeString('Statistics', '{}');
        $this->RegisterAttributeString('LastPositions', '{}');
        // pet photos: own upload (media Photo_<pet>) > photo of the Sure Petcare app (media CloudPhoto_<pet>) > bundled placeholders
        $this->RegisterAttributeString('CloudPhotos', '{}');
        $this->RegisterAttributeInteger('PhotoVersion', 0);
        $this->RegisterAttributeString('Pending', '{}');
        // running special lock period: key, name, from, to, mode, previous lock modes, flaps done, pets outside at the start
        $this->RegisterAttributeString('SpecialLock', '{}');
        // "Active" of each period as last seen in the form (a change in the form overrides the switch variable)
        $this->RegisterAttributeString('SpecialSeen', '[]');
        // login failure already reported to the notification script (once until the login works again)
        $this->RegisterAttributeBoolean('LoginReported', false);

        $this->RegisterTimer('Update', 0, 'SUREFLAP_Update($_IPS[\'TARGET\']);');

        // The instance itself is a tile of the tile visualization (HTML-SDK)
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterProfiles();
        $this->RegisterVariableInteger('LastUpdate', $this->Translate('Last update'), '~UnixTimestamp', 900);
        $this->MaintainVariable('StatusTile', $this->Translate('Status tile'), VARIABLETYPE_STRING, '~HTMLBox', 1, $this->ReadPropertyBoolean('ShowStatusTile'));
        $this->MaintainSpecialSwitches();
        $special = $this->SpecialConfigured() || $this->ReadAttributeString('SpecialLock') !== '{}';
        $this->MaintainVariable('SpecialLock', $this->Translate('Special lock period active'), VARIABLETYPE_BOOLEAN, 'SUREFLAP.Active', 8, $special);

        if ($this->ReadAttributeString('ClientId') === '') {
            $this->WriteAttributeString('ClientId', (string) random_int(1000000000, 1999999999));
        }
        if ($this->ReadPropertyString('Username') === '' || $this->ReadPropertyString('Password') === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetStatus(self::STATUS_NO_CREDENTIALS);
            $this->UpdateTile();
            return;
        }
        // new credentials -> new login
        $this->WriteAttributeString('Token', '');
        $this->WriteAttributeInteger('Failures', 0);
        $this->WriteAttributeInteger('LastStatistics', 0);
        $this->SetStatus(IS_ACTIVE);
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->SetTimerInterval('Update', 2000);
        }
        $this->UpdateTile();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $state = json_decode($this->ReadAttributeString('State'), true) ?: [];
        $lines = [];
        foreach ($state['devices'] ?? [] as $d) {
            $lines[] = $d['name'] . ' (' . $this->Translate(self::PRODUCTS[$d['product']] ?? ('Product ' . $d['product'])) . ', ID ' . $d['id'] . ')';
        }
        foreach ($state['pets'] ?? [] as $p) {
            $lines[] = $p['name'] . ' (' . $this->Translate('Pet') . ', ID ' . $p['id'] . ')';
        }
        $form['actions'][] = ['type' => 'Label', 'caption' => $this->Translate('Found') . ': ' . ($lines === [] ? '–' : implode(' · ', $lines))];
        $windows = $this->SpecialWindows(time());
        $form['actions'][] = ['type' => 'Label', 'caption' => $this->Translate('Next special lock period') . ': ' . ($windows === [] ? '–'
            : $windows[0]['name'] . ' ' . date('d.m.Y H:i', $windows[0]['from']) . ' – ' . date('d.m.Y H:i', $windows[0]['to'])
            . ' (' . $this->Translate(self::LOCK_MODES[$windows[0]['mode']]) . ')')];
        $error = $this->ReadAttributeString('LastError');
        if ($error !== '') {
            $form['actions'][] = ['type' => 'Label', 'caption' => $this->Translate('Last error') . ': ' . $error];
        }

        // photos: one row per pet of the account (any number of pets)
        $rows = [];
        foreach (array_values($state['pets'] ?? []) as $index => $pet) {
            $id = (int) $pet['id'];
            $source = $this->MediaID('Photo_' . $id) ? 'Own photo' : ($this->MediaID('CloudPhoto_' . $id) ? 'Photo of the Sure Petcare app' : 'Placeholder');
            $rows[] = ['type' => 'RowLayout', 'items' => [
                ['type' => 'Image', 'image' => $this->PetPhoto($id, $index), 'width' => 90, 'height' => 68],
                ['type' => 'Label', 'caption' => $pet['name'] . ' (' . $this->Translate($source) . ')', 'width' => '220px'],
                ['type' => 'SelectFile', 'name' => 'PhotoFile' . $id, 'caption' => 'Photo', 'extensions' => '.jpg,.jpeg,.png,.webp'],
                ['type' => 'Button', 'caption' => 'Save photo', 'onClick' => 'echo SUREFLAP_SetPetPhoto($id, ' . $id . ', $PhotoFile' . $id . ');'],
                ['type' => 'Button', 'caption' => 'Remove', 'onClick' => 'echo SUREFLAP_SetPetPhoto($id, ' . $id . ', "");']
            ]];
        }
        if ($rows === []) {
            $rows[] = ['type' => 'Label', 'caption' => 'The pets appear here after the first update.'];
        }
        array_unshift($rows, ['type' => 'Label', 'caption' => 'Without an own photo the photo of the Sure Petcare app is used, otherwise a placeholder.']);
        $form['actions'][] = ['type' => 'ExpansionPanel', 'caption' => 'Photos of the pets', 'items' => $rows];
        return (string) json_encode($form);
    }

    public function GetVisualizationTile(): string
    {
        $json = json_encode($this->TileData(true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        return str_replace('/*__DATA__*/null', (string) $json, (string) file_get_contents(__DIR__ . '/tile.html'));
    }

    public function RequestAction($Ident, $Value): void
    {
        $parts = explode('_', (string) $Ident);
        $id = (int) ($parts[1] ?? 0);
        switch ($parts[0]) {
            case 'Update':
                $this->Update();
                return;
            case 'Flap':
                $this->SetLockMode($id, (int) $Value);
                return;
            case 'Hub':
                $this->SetHubLED($id, (int) $Value);
                return;
            case 'PetLocation':
                $this->SetPetLocation($id, (int) $Value);
                return;
            case 'PetMode':
                $this->SetPetMode($id, (int) ($parts[2] ?? 0), (int) $Value);
                return;
            case 'Curfew':
                $this->SetCurfew($id, (bool) $Value, $this->CurfewTime('CurfewLock_' . $id, '22:00'), $this->CurfewTime('CurfewUnlock_' . $id, '06:00'));
                return;
            case 'SpecialEnabled':
                $this->SetValue($Ident, (bool) $Value);
                // start or end of the period at once (next update in 1 s)
                $this->SetTimerInterval('Update', 1000);
                $this->UpdateTile();
                return;
            case 'CurfewLock':
            case 'CurfewUnlock':
                $time = $this->NormalizeTime((string) $Value);
                if ($time === null) {
                    throw new Exception($this->Translate('Time format HH:MM expected'));
                }
                $this->SetValue($Ident, $time);
                if ((bool) $this->GetValueOrNull('Curfew_' . $id)) {
                    $this->SetCurfew($id, true, $this->CurfewTime('CurfewLock_' . $id, '22:00'), $this->CurfewTime('CurfewUnlock_' . $id, '06:00'));
                }
                return;
        }
        throw new Exception('Invalid ident ' . $Ident);
    }

    /**
     * Reads all devices and pets from the cloud (timer). Returns false on error.
     */
    public function Update(): bool
    {
        if ($this->GetStatus() === self::STATUS_NO_CREDENTIALS) {
            return false;
        }
        $result = $this->Api('GET', '/api/me/start');
        if ($result['code'] !== 200 || !isset($result['data']['data'])) {
            $this->Failed($result);
            return false;
        }
        $data = $result['data']['data'];
        $household = (int) ($data['households'][0]['id'] ?? 0);
        $this->WriteAttributeInteger('HouseholdId', $household);

        $pets = [];
        $hidden = $this->HiddenPets();
        foreach ($data['pets'] ?? [] as $pet) {
            // hidden pets (e.g. deceased): no variables, no tile, no statistics, not passed on – existing objects stay untouched
            if (isset($hidden[(string) $pet['id']]) || isset($hidden[mb_strtolower(trim((string) ($pet['name'] ?? '')))])) {
                continue;
            }
            $pets[(int) $pet['id']] = $pet;
        }
        $this->pending = json_decode($this->ReadAttributeString('Pending'), true) ?: [];
        $loaded = $this->pending;
        $devices = $this->ProcessDevices($data['devices'] ?? [], $pets);
        $petState = $this->ProcessPets($pets);
        // remove only the confirmed/expired entries (a command may have added one meanwhile)
        $current = json_decode($this->ReadAttributeString('Pending'), true) ?: [];
        foreach (array_diff_key($loaded, $this->pending) as $ident => $entry) {
            if (($current[$ident]['since'] ?? null) === $entry['since']) {
                unset($current[$ident]);
            }
        }
        $this->WriteAttributeString('Pending', (string) json_encode($current));

        $state = ['household' => $household, 'devices' => $devices, 'pets' => $petState, 'time' => time()];
        $this->WriteAttributeString('State', (string) json_encode($state, JSON_UNESCAPED_UNICODE));

        if ($this->StatisticsDue($petState)) {
            $this->UpdateStatistics($household, $petState);
        }
        $this->CheckSpecialLocks($devices, $petState);

        if ($this->ReadAttributeInteger('Failures') > 0 || $this->GetStatus() !== IS_ACTIVE) {
            $this->LogMessage($this->Translate('Connection to the Sure Petcare cloud restored'), KL_NOTIFY);
        }
        $this->WriteAttributeInteger('Failures', 0);
        $this->WriteAttributeString('LastError', '');
        if ($this->ReadAttributeBoolean('LoginReported')) {
            $this->WriteAttributeBoolean('LoginReported', false);
            $this->Notify('login_ok', $this->Translate('Login to the Sure Petcare cloud works again'), [], []);
        }
        if ($this->GetStatus() !== IS_ACTIVE) {
            $this->SetStatus(IS_ACTIVE);
        }
        $this->SetValue('LastUpdate', time());
        $this->SetNextTimer();
        $this->UpdateTile();
        return true;
    }

    /**
     * Lock mode of a flap: 0 open, 1 only in (pets stay inside), 2 only out (pets stay outside), 3 locked.
     */
    public function SetLockMode(int $DeviceID, int $Mode): bool
    {
        if (!isset(self::LOCK_MODES[$Mode])) {
            throw new Exception($this->Translate('Invalid lock mode'));
        }
        return $this->Command('PUT', '/api/device/' . $DeviceID . '/control', ['locking' => $Mode], 'Flap_' . $DeviceID, $Mode);
    }

    /**
     * LED of the hub: 0 off, 1 dimmed, 2 bright.
     */
    public function SetHubLED(int $DeviceID, int $Mode): bool
    {
        if (!isset(self::LED_API[$Mode])) {
            throw new Exception($this->Translate('Invalid LED mode'));
        }
        return $this->Command('PUT', '/api/device/' . $DeviceID . '/control', ['led_mode' => self::LED_API[$Mode]], 'Hub_' . $DeviceID, $Mode);
    }

    /**
     * Corrects the location of a pet in the cloud: 1 inside, 2 outside.
     */
    public function SetPetLocation(int $PetID, int $Location): bool
    {
        if ($Location !== 1 && $Location !== 2) {
            throw new Exception($this->Translate('Invalid location'));
        }
        return $this->Command('POST', '/api/pet/' . $PetID . '/position', ['where' => $Location, 'since' => gmdate('Y-m-d\TH:i:s+00:00')], 'PetLocation_' . $PetID, $Location);
    }

    /**
     * Pet mode at a Microchip Cat Flap Connect: 2 outdoor pet, 3 indoor pet (the flap does not let it out).
     */
    public function SetPetMode(int $DeviceID, int $PetID, int $Mode): bool
    {
        if (!isset(self::PET_MODES[$Mode])) {
            throw new Exception($this->Translate('Invalid pet mode'));
        }
        $tag = 0;
        foreach (json_decode($this->ReadAttributeString('State'), true)['pets'] ?? [] as $pet) {
            if ((int) $pet['id'] === $PetID) {
                $tag = (int) $pet['tag'];
            }
        }
        if ($tag === 0) {
            throw new Exception($this->Translate('Pet not found – run an update first'));
        }
        return $this->Command('PUT', '/api/v2/device/' . $DeviceID . '/tag/async', [['tag_id' => $tag, 'request_action' => 0, 'profile' => $Mode]], 'PetMode_' . $DeviceID . '_' . $PetID, $Mode);
    }

    /**
     * Curfew (first curfew of the flap, local times "HH:MM"). Further curfews of a cat flap stay untouched.
     */
    public function SetCurfew(int $DeviceID, bool $Enabled, string $LockTime, string $UnlockTime): bool
    {
        $lock = $this->NormalizeTime($LockTime);
        $unlock = $this->NormalizeTime($UnlockTime);
        if ($lock === null || $unlock === null) {
            throw new Exception($this->Translate('Time format HH:MM expected'));
        }
        $device = $this->StateDevice($DeviceID);
        if ($device === null) {
            throw new Exception($this->Translate('Device not found – run an update first'));
        }
        $entry = ['enabled' => $Enabled, 'lock_time' => $this->LocalToUtc($lock), 'unlock_time' => $this->LocalToUtc($unlock)];
        if ((int) $device['product'] === self::PRODUCT_PET_DOOR) {
            $curfew = $entry;
        } else {
            $curfew = $device['curfewRaw'] ?? [];
            $curfew[0] = $entry;
        }
        $ok = $this->Command('PUT', '/api/device/' . $DeviceID . '/control/async', ['curfew' => $curfew], 'Curfew_' . $DeviceID, $Enabled);
        if ($ok) {
            $this->SetValueIfChanged('CurfewLock_' . $DeviceID, $lock);
            $this->SetValueIfChanged('CurfewUnlock_' . $DeviceID, $unlock);
        }
        return $ok;
    }

    /**
     * Tests the login with the configured credentials (button in the form).
     */
    /**
     * Own photo of a pet (base64 of a JPG/PNG/WebP file, e.g. from the form), '' removes it (then the photo of the app or a placeholder is used).
     */
    public function SetPetPhoto(int $PetID, string $Image): string
    {
        if ($Image === '') {
            $this->DeleteMedia('Photo_' . $PetID);
            $text = $this->Translate('Photo removed');
        } else {
            $binary = base64_decode(preg_replace('/^data:[^,]*,/', '', $Image), true);
            $name = $PetID;
            foreach (json_decode($this->ReadAttributeString('State'), true)['pets'] ?? [] as $pet) {
                if ((int) $pet['id'] === $PetID) {
                    $name = $pet['name'];
                }
            }
            $error = $binary === false ? $this->Translate('This is not an image (JPG, PNG or WebP)') : $this->StorePhoto('Photo_' . $PetID, $name . ' (' . $this->Translate('photo') . ')', $binary);
            if ($error !== '') {
                return $error;
            }
            $text = $this->Translate('Photo saved');
        }
        $this->WriteAttributeInteger('PhotoVersion', $this->ReadAttributeInteger('PhotoVersion') + 1);
        $this->UpdateTile();
        $this->ReloadForm();
        return $text;
    }

    public function TestLogin(): string
    {
        $this->WriteAttributeString('Token', '');
        $code = $this->Login();
        if ($code === 200) {
            $this->Update();
            return $this->Translate('Login successful');
        }
        return $this->Translate('Login failed') . ': ' . $this->ReadAttributeString('LastError');
    }

    /**
     * Announcement interface v1 (for announcement modules such as "Info Announcements"):
     * per pet inside / outside since (info; alert if outside while a curfew or special lock period is active or the flap only lets in),
     * battery at 20 % or less and devices offline (notice), unknown animals today (info).
     * $Context (morning, noon, evening, now) is not used. Returns JSON {"version":1,"source","items":[{"topic","text","severity","reason"}]}.
     */
    public function GetAnnouncement(string $Context): string
    {
        $state = json_decode($this->ReadAttributeString('State'), true) ?: [];
        $value = function (string $ident)
        {
            $id = @$this->GetIDForIdent($ident);
            return $id ? GetValue($id) : null;
        };
        $items = [];
        $last = (int) ($state['time'] ?? 0);
        if ($last > 0 && time() - $last > $this->StaleAfter()) {
            $items[] = ['topic' => 'stale', 'severity' => 1, 'reason' => '',
                'text'          => sprintf($this->Translate('Sure Petcare: no update since %s.'), date(date('Y-m-d', $last) === date('Y-m-d') ? 'H:i' : 'd.m. H:i', $last))];
        }
        $locked = $value('SpecialLock') === true;
        foreach ($state['devices'] ?? [] as $device) {
            $id = (int) ($device['id'] ?? 0);
            if ($value('CurfewActive_' . $id) === true || in_array($value('Flap_' . $id), [1, 3], true)) {
                $locked = true;
            }
            $name = (string) ($device['name'] ?? '');
            if ($value('Connection_' . $id) === false) {
                $items[] = ['topic' => 'offline', 'severity' => 1, 'reason' => '', 'text' => sprintf($this->Translate('%s is offline.'), $name)];
            }
            $battery = $value('Battery_' . $id);
            if ($battery !== null && (int) $battery <= 20) {
                $items[] = ['topic' => 'battery', 'severity' => 1, 'reason' => '',
                    'text'          => sprintf($this->Translate('%s: battery %d %%, please replace.'), $name, (int) $battery)];
            }
        }
        foreach ($state['pets'] ?? [] as $pet) {
            $name = (string) ($pet['name'] ?? '');
            $where = (int) ($value('PetLocation_' . (int) $pet['id']) ?? ($pet['where'] ?? 0));
            if ($where !== 1 && $where !== 2) {
                continue;
            }
            $since = (int) ($value('PetSince_' . (int) $pet['id']) ?? ($pet['since'] ?? 0));
            $when = $since > 0 ? ' ' . sprintf($this->Translate('since %s'), date(date('Y-m-d', $since) === date('Y-m-d') ? 'H:i' : 'j.n. H:i', $since)) : '';
            $outside = $where === 2;
            $alert = $outside && $locked;
            $items[] = ['topic' => 'pet', 'severity' => $alert ? 2 : 0, 'reason' => $alert ? sprintf($this->Translate('%s outside'), $name) : '',
                'text'          => sprintf($this->Translate($outside ? '%s is outside%s.' : '%s is inside%s.'), $name, $when)];
        }
        $unknown = (int) $value('UnknownToday');
        if ($unknown > 0) {
            $items[] = ['topic' => 'unknown', 'severity' => 0, 'reason' => '',
                'text'          => sprintf($this->Translate($unknown === 1 ? 'One unknown animal at the flap today.' : '%d unknown animals at the flap today.'), $unknown)];
        }
        return (string) json_encode(['version' => 1, 'source' => IPS_GetName($this->InstanceID), 'items' => $items], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Last state as JSON (devices, pets, statistics) for own scripts.
     */
    public function GetState(): string
    {
        $state = json_decode($this->ReadAttributeString('State'), true) ?: [];
        $state['statistics'] = json_decode($this->ReadAttributeString('Statistics'), true) ?: [];
        return (string) json_encode($state, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Takes over the variables of an instance of the old module "SurePetcare" (SimonS): pet locations, lock mode,
     * battery, connection and hub LED keep their object IDs (scripts, links, archive). The old instance is stopped.
     */
    public function MigrateLegacy(int $OldInstanceID): string
    {
        if (!IPS_InstanceExists($OldInstanceID) || IPS_GetInstance($OldInstanceID)['ModuleInfo']['ModuleID'] !== self::LEGACY_MODULE) {
            throw new Exception($this->Translate('This is not an instance of the module SurePetcare'));
        }
        // stop the old instance (no more updates that recreate the variables)
        if (@IPS_GetProperty($OldInstanceID, 'UpdateTimer') === true) {
            IPS_SetProperty($OldInstanceID, 'UpdateTimer', false);
            IPS_ApplyChanges($OldInstanceID);
        }
        $moved = [];
        $skipped = [];
        foreach (IPS_GetChildrenIDs($OldInstanceID) as $child) {
            $object = IPS_GetObject($child);
            $ident = $object['ObjectIdent'];
            if ($object['ObjectType'] !== OBJECTTYPE_VARIABLE || !preg_match('/^(PetLocation|Flap|Hub|Battery|Connection)_\d+$/', $ident)) {
                continue;
            }
            if (@$this->GetIDForIdent($ident)) {
                $skipped[] = '#' . $child . ' ' . $ident;
                continue;
            }
            IPS_SetIdent($child, '');
            IPS_SetParent($child, $this->InstanceID);
            IPS_SetIdent($child, $ident);
            $moved[] = '#' . $child . ' ' . $ident;
        }
        $this->LogMessage('MigrateLegacy #' . $OldInstanceID . ': ' . implode(', ', $moved), KL_NOTIFY);
        if ($this->GetStatus() === IS_ACTIVE) {
            $this->Update();
        }
        return $this->Translate('Taken over') . ': ' . ($moved === [] ? '–' : implode(', ', $moved))
            . ($skipped === [] ? '' : "\n" . $this->Translate('Skipped (already exists)') . ': ' . implode(', ', $skipped));
    }

    // ---------------------------------------------------------------- devices and pets

    private function ProcessDevices(array $devices, array $pets): array
    {
        $tagToPet = [];
        foreach ($pets as $id => $pet) {
            $tagToPet[(int) ($pet['tag_id'] ?? 0)] = $id;
        }
        $result = [];
        $position = 100;
        foreach ($devices as $device) {
            $id = (int) $device['id'];
            $product = (int) $device['product_id'];
            $name = trim((string) ($device['name'] ?? ''));
            if ($name === '') {
                $name = $this->Translate(self::PRODUCTS[$product] ?? 'Device');
            }
            $control = $device['control'] ?? [];
            $status = $device['status'] ?? [];
            $entry = ['id' => $id, 'product' => $product, 'name' => $name, 'online' => (bool) ($status['online'] ?? false)];

            $this->MaintainVariable('Connection_' . $id, $name . ' ' . $this->Translate('online'), VARIABLETYPE_BOOLEAN, 'SUREFLAP.Online', $position + 1, true);
            $this->SetValueIfChanged('Connection_' . $id, $entry['online']);

            if ($product === self::PRODUCT_HUB) {
                $api = (int) ($control['led_mode'] ?? $status['led_mode'] ?? 0);
                $led = $this->Held('Hub_' . $id, (int) (array_search($api, self::LED_API, true) ?: 0));
                $this->MaintainVariable('Hub_' . $id, $name . ' LED', VARIABLETYPE_INTEGER, 'SUREFLAP.LED', $position, true);
                $this->EnableAction('Hub_' . $id);
                $this->SetValueIfChanged('Hub_' . $id, $led);
                $entry['led'] = $led;
            }

            if (isset($status['battery'])) {
                $voltage = round((float) $status['battery'], 2);
                $percent = $this->BatteryPercent($voltage, $product);
                $this->MaintainVariable('Battery_' . $id, $name . ' ' . $this->Translate('battery'), VARIABLETYPE_INTEGER, '~Battery.100', $position + 2, true);
                $this->MaintainVariable('Voltage_' . $id, $name . ' ' . $this->Translate('battery voltage'), VARIABLETYPE_FLOAT, 'SUREFLAP.Voltage', $position + 3, true);
                $this->SetValueIfChanged('Battery_' . $id, $percent);
                $this->SetValueIfChanged('Voltage_' . $id, $voltage);
                $entry['battery'] = $percent;
                $entry['voltage'] = $voltage;
            }
            if (isset($status['signal']['device_rssi'])) {
                $this->MaintainVariable('Signal_' . $id, $name . ' ' . $this->Translate('signal'), VARIABLETYPE_INTEGER, 'SUREFLAP.Signal', $position + 4, true);
                $this->SetValueIfChanged('Signal_' . $id, (int) round((float) $status['signal']['device_rssi']));
                $entry['signal'] = (int) round((float) $status['signal']['device_rssi']);
            }

            if ($product === self::PRODUCT_PET_DOOR || $product === self::PRODUCT_CAT_FLAP || $product === 32) {
                $lock = (int) ($control['locking'] ?? $status['locking']['mode'] ?? 0);
                $lock = $this->Held('Flap_' . $id, $lock > 3 ? 0 : $lock);
                if ($lock > 3) {
                    $lock = 0;
                }
                $this->MaintainVariable('Flap_' . $id, $name . ' ' . $this->Translate('lock mode'), VARIABLETYPE_INTEGER, 'SUREFLAP.Lock', $position, true);
                $this->EnableAction('Flap_' . $id);
                $this->SetValueIfChanged('Flap_' . $id, $lock);
                $entry['lock'] = $lock;

                // curfew: cat flap = list (up to 4), pet door = one object; times in UTC
                $curfew = $control['curfew'] ?? [];
                if (isset($curfew['lock_time'])) {
                    $curfew = [$curfew];
                }
                $entry['curfewRaw'] = array_values($curfew);
                $first = $curfew[0] ?? null;
                $enabled = $this->Held('Curfew_' . $id, $first !== null && (bool) ($first['enabled'] ?? false));
                $lockTime = $first !== null ? $this->UtcToLocal((string) $first['lock_time']) : $this->CurfewTime('CurfewLock_' . $id, '22:00');
                $unlockTime = $first !== null ? $this->UtcToLocal((string) $first['unlock_time']) : $this->CurfewTime('CurfewUnlock_' . $id, '06:00');
                $active = false;
                foreach ($curfew as $c) {
                    if ((bool) ($c['enabled'] ?? false) && $this->InWindow($this->UtcToLocal((string) $c['lock_time']), $this->UtcToLocal((string) $c['unlock_time']))) {
                        $active = true;
                    }
                }
                $this->MaintainVariable('Curfew_' . $id, $name . ' ' . $this->Translate('curfew'), VARIABLETYPE_BOOLEAN, '~Switch', $position + 5, true);
                $this->EnableAction('Curfew_' . $id);
                $this->MaintainVariable('CurfewLock_' . $id, $name . ' ' . $this->Translate('curfew locks at'), VARIABLETYPE_STRING, '', $position + 6, true);
                $this->EnableAction('CurfewLock_' . $id);
                $this->MaintainVariable('CurfewUnlock_' . $id, $name . ' ' . $this->Translate('curfew unlocks at'), VARIABLETYPE_STRING, '', $position + 7, true);
                $this->EnableAction('CurfewUnlock_' . $id);
                $this->MaintainVariable('CurfewActive_' . $id, $name . ' ' . $this->Translate('curfew active'), VARIABLETYPE_BOOLEAN, 'SUREFLAP.Active', $position + 8, true);
                $this->SetValueIfChanged('Curfew_' . $id, $enabled);
                $this->SetValueIfChanged('CurfewLock_' . $id, $lockTime);
                $this->SetValueIfChanged('CurfewUnlock_' . $id, $unlockTime);
                $this->SetValueIfChanged('CurfewActive_' . $id, $active);
                $entry['curfew'] = ['enabled' => $enabled, 'lock' => $lockTime, 'unlock' => $unlockTime, 'active' => $active, 'count' => count($curfew)];

                // indoor / outdoor pet (Microchip Cat Flap Connect only)
                if ($product === self::PRODUCT_CAT_FLAP) {
                    $entry['petModes'] = [];
                    $p = 0;
                    foreach ($device['tags'] ?? [] as $tag) {
                        $petId = $tagToPet[(int) $tag['id']] ?? 0;
                        if ($petId === 0) {
                            continue;
                        }
                        $mode = $this->Held('PetMode_' . $id . '_' . $petId, (int) ($tag['profile'] ?? 2) === 3 ? 3 : 2);
                        $ident = 'PetMode_' . $id . '_' . $petId;
                        $this->MaintainVariable($ident, $pets[$petId]['name'] . ' ' . $this->Translate('at') . ' ' . $name, VARIABLETYPE_INTEGER, 'SUREFLAP.PetMode', $position + 10 + $p++, true);
                        $this->EnableAction($ident);
                        $this->SetValueIfChanged($ident, $mode);
                        $entry['petModes'][(string) $petId] = $mode;
                    }
                }
            }
            $result[] = $entry;
            $position += 20;
        }
        return $result;
    }

    /** Hidden pets from the property: keys = pet ID or lower-case name. */
    private function HiddenPets(): array
    {
        $result = [];
        foreach (json_decode($this->ReadPropertyString('HiddenPets'), true) ?: [] as $row) {
            $value = mb_strtolower(trim((string) ($row['Pet'] ?? '')));
            if ($value !== '') {
                $result[$value] = true;
            }
        }
        return $result;
    }

    private function ProcessPets(array $pets): array
    {
        $result = [];
        $position = 10;
        foreach ($pets as $id => $pet) {
            $name = (string) $pet['name'];
            $where = (int) ($pet['position']['where'] ?? 0);
            $since = isset($pet['position']['since']) ? (int) strtotime((string) $pet['position']['since']) : 0;
            $held = $this->pending['PetLocation_' . $id] ?? null;
            $heldWhere = $this->Held('PetLocation_' . $id, $where);
            if ($heldWhere !== $where && $held !== null) {
                $where = $heldWhere;
                $since = (int) $held['since'];
            }
            $this->MaintainVariable('PetLocation_' . $id, $name, VARIABLETYPE_INTEGER, 'SUREFLAP.Location', $position, true);
            $this->EnableAction('PetLocation_' . $id);
            if ($where === 1 || $where === 2) {
                $this->SetValueIfChanged('PetLocation_' . $id, $where);
            }
            $this->MaintainVariable('PetSince_' . $id, $name . ' ' . $this->Translate('since'), VARIABLETYPE_INTEGER, '~UnixTimestamp', $position + 1, true);
            $this->SetValueIfChanged('PetSince_' . $id, $since);
            $this->MaintainVariable('PetOutings_' . $id, $name . ' ' . $this->Translate('outings today'), VARIABLETYPE_INTEGER, 'SUREFLAP.Count', $position + 2, true);
            $this->MaintainVariable('PetOutside_' . $id, $name . ' ' . $this->Translate('outside today'), VARIABLETYPE_INTEGER, 'SUREFLAP.Minutes', $position + 3, true);
            $this->MaintainVariable('PetOutsideAverage_' . $id, $name . ' ' . $this->Translate('outside per day (7 days)'), VARIABLETYPE_INTEGER, 'SUREFLAP.Minutes', $position + 4, true);
            $this->MaintainVariable('PetLongest_' . $id, $name . ' ' . $this->Translate('longest outing today'), VARIABLETYPE_INTEGER, 'SUREFLAP.Minutes', $position + 5, true);
            $this->MaintainVariable('PetFirstOut_' . $id, $name . ' ' . $this->Translate('first out today'), VARIABLETYPE_INTEGER, '~UnixTimestampTime', $position + 6, true);
            $this->MaintainVariable('PetLastIn_' . $id, $name . ' ' . $this->Translate('last in today'), VARIABLETYPE_INTEGER, '~UnixTimestampTime', $position + 7, true);
            $this->MaintainVariable('PetLooked_' . $id, $name . ' ' . $this->Translate('looked through today'), VARIABLETYPE_INTEGER, 'SUREFLAP.Count', $position + 8, true);
            $result[] = ['id' => $id, 'name' => $name, 'where' => $where, 'since' => $since, 'tag' => (int) ($pet['tag_id'] ?? 0),
                'device'      => (int) ($pet['position']['device_id'] ?? 0)];
            $position += 10;
        }
        $this->SyncCloudPhotos($pets);
        return $result;
    }

    /** Downloads the photos of the Sure Petcare app once per photo (photo_id), downscaled, as hidden media objects. */
    private function SyncCloudPhotos(array $pets): void
    {
        $known = json_decode($this->ReadAttributeString('CloudPhotos'), true) ?: [];
        $missing = [];
        foreach ($pets as $id => $pet) {
            $photoId = (int) ($pet['photo_id'] ?? 0);
            if (($known[(string) $id] ?? -1) !== $photoId) {
                $missing[$id] = $photoId;
            }
        }
        if ($missing === []) {
            return;
        }
        $result = $this->Api('GET', '/api/pet?with[]=photo');
        if ($result['code'] !== 200) {
            return;
        }
        foreach ($result['data']['data'] ?? [] as $pet) {
            $id = (int) $pet['id'];
            if (!array_key_exists($id, $missing)) {
                continue;
            }
            $url = (string) ($pet['photo']['location'] ?? '');
            if ($url === '') {
                $this->DeleteMedia('CloudPhoto_' . $id);
            } else {
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true]);
                $image = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($code !== 200 || !is_string($image) || $this->StorePhoto('CloudPhoto_' . $id, $pet['name'] . ' (Sure Petcare)', $image) === '') {
                    continue;
                }
            }
            $known[(string) $id] = $missing[$id];
        }
        $this->WriteAttributeString('CloudPhotos', (string) json_encode($known));
        $this->WriteAttributeInteger('PhotoVersion', $this->ReadAttributeInteger('PhotoVersion') + 1);
    }

    /** Stores an image (binary) downscaled to max. 600 px as hidden media object. Returns '' or an error text. */
    private function StorePhoto(string $ident, string $name, string $image): string
    {
        $info = @getimagesizefromstring($image);
        if ($info === false) {
            return $this->Translate('This is not an image (JPG, PNG or WebP)');
        }
        if (function_exists('imagecreatefromstring')) {
            $source = @imagecreatefromstring($image);
            if ($source !== false) {
                $w = imagesx($source);
                $h = imagesy($source);
                $scale = min(1, 600 / max($w, $h));
                $target = imagecreatetruecolor((int) round($w * $scale), (int) round($h * $scale));
                imagecopyresampled($target, $source, 0, 0, 0, 0, imagesx($target), imagesy($target), $w, $h);
                ob_start();
                imagejpeg($target, null, 82);
                $image = (string) ob_get_clean();
            }
        } elseif (strlen($image) > 1500000) {
            return $this->Translate('The image is too large (max. 1.5 MB)');
        }
        $id = $this->MediaID($ident);
        if ($id === 0) {
            $id = IPS_CreateMedia(MEDIATYPE_IMAGE);
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, $ident);
            IPS_SetHidden($id, true);
            IPS_SetPosition($id, 990);
            IPS_SetMediaFile($id, 'media/sureflap_' . $this->InstanceID . '_' . $ident . '.jpg', false);
        }
        IPS_SetName($id, $name);
        IPS_SetMediaContent($id, base64_encode($image));
        return '';
    }

    private function MediaID(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        return $id === false ? 0 : (int) $id;
    }

    private function DeleteMedia(string $ident): void
    {
        $id = $this->MediaID($ident);
        if ($id > 0) {
            IPS_DeleteMedia($id, true);
        }
    }

    /** Photo of a pet as data URI: own photo > photo of the Sure Petcare app > placeholder (alternating). */
    private function PetPhoto(int $petId, int $index): string
    {
        foreach (['Photo_', 'CloudPhoto_'] as $prefix) {
            $id = $this->MediaID($prefix . $petId);
            if ($id > 0) {
                $content = IPS_GetMediaContent($id);
                if ($content !== '') {
                    return 'data:image/jpeg;base64,' . $content;
                }
            }
        }
        $file = __DIR__ . '/imgs/placeholder' . ($index % 2 + 1) . '.jpg';
        return 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($file));
    }

    private function PetPhotos(array $pets): array
    {
        $photos = [];
        foreach (array_values($pets) as $index => $pet) {
            $photos[(string) $pet['id']] = $this->PetPhoto((int) $pet['id'], $index);
        }
        return $photos;
    }

    // ---------------------------------------------------------------- statistics (outings per pet)

    private function StatisticsDue(array $pets): bool
    {
        $positions = [];
        foreach ($pets as $pet) {
            $positions[(string) $pet['id']] = $pet['where'] . '@' . $pet['since'];
        }
        $changed = $positions !== (json_decode($this->ReadAttributeString('LastPositions'), true) ?: []);
        $this->WriteAttributeString('LastPositions', (string) json_encode($positions));
        $last = $this->ReadAttributeInteger('LastStatistics');
        // new day, movement or interval
        return $changed || date('Ymd', $last) !== date('Ymd') || time() - $last >= max(60, $this->ReadPropertyInteger('StatisticsInterval'));
    }

    private function UpdateStatistics(int $household, array $pets): void
    {
        if ($household === 0) {
            return;
        }
        $now = time();
        $today = (int) strtotime('today');
        $weekStart = (int) strtotime('-7 days', $today);
        $statistics = json_decode($this->ReadAttributeString('Statistics'), true) ?: [];
        foreach ($pets as $pet) {
            $id = (int) $pet['id'];
            $path = '/api/v2/report/household/' . $household . '/pet/' . $id . '/aggregate?from=' . rawurlencode(gmdate('Y-m-d\TH:i:s+00:00', $weekStart))
                . '&to=' . rawurlencode(gmdate('Y-m-d\TH:i:s+00:00', $now));
            $result = $this->Api('GET', $path);
            if ($result['code'] !== 200) {
                $this->SendDebug('Statistics', 'Pet ' . $id . ': HTTP ' . $result['code'], 0);
                continue;
            }
            $outings = 0;
            $outsideToday = 0;
            $outsideWeek = 0;
            $segments = [];
            $intervals = [];
            $longest = 0;
            $firstOut = 0;
            $lastIn = 0;
            $prevFrom = 0;
            $isOutside = (int) $pet['where'] === 2 && (int) $pet['since'] > 0;
            foreach ($result['data']['data']['movement']['datapoints'] ?? [] as $dp) {
                $from = (int) strtotime((string) ($dp['from'] ?? ''));
                if ($from <= 0) {
                    continue;
                }
                // only an outing of a pet that is outside right now is open; datapoints without end are incomplete records
                // (the report marks old incomplete records as active too -> only the outing that started with the current position)
                $active = (bool) ($dp['active'] ?? false) && $isOutside && abs($from - (int) $pet['since']) <= 600;
                // an outing that is open for days is split by the report (window start, days); a part that ends after the pet
                // went out cannot be a return -> it belongs to the current outing (no "last in", runs until now)
                if (!$active && $isOutside && $from >= (int) $pet['since'] - 120) {
                    $active = true;
                }
                if ($active) {
                    $to = $now;
                } elseif (!empty($dp['to'])) {
                    $to = (int) strtotime((string) $dp['to']);
                } elseif ((int) ($dp['duration'] ?? 0) > 0) {
                    $to = $from + (int) $dp['duration'];
                } else {
                    continue;
                }
                if ($to <= $from) {
                    continue;
                }
                // the report splits an outing over midnight: the part from 0:00 is no new outing
                $continued = abs($from - $today) <= 90;
                if ($from >= $today && !$continued) {
                    $outings++;
                    $firstOut = $firstOut === 0 ? $from : min($firstOut, $from);
                }
                if ($from >= $today) {
                    $longest = max($longest, $to - ($continued ? $prevFrom : $from));
                }
                $prevFrom = $from;
                if (!$active && $to >= $today && ($to < $now - 120 || !$isOutside)) {
                    $lastIn = max($lastIn, $to);
                }
                $intervals[] = [$from, $to, $active];
            }
            // the pet is outside right now but the report does not know the outing yet
            // (checked against the unclipped intervals: an outing older than 24 h is no longer in the 24-h segments)
            if ($isOutside && !$this->Covered($intervals, (int) $pet['since'])) {
                if ($pet['since'] >= $today) {
                    $outings++;
                    $firstOut = $firstOut === 0 ? (int) $pet['since'] : min($firstOut, (int) $pet['since']);
                    $longest = max($longest, $now - (int) $pet['since']);
                }
                $intervals[] = [(int) $pet['since'], $now, true];
            }
            // overlapping parts (report split + open outing) must not be counted twice
            foreach ($this->MergeIntervals($intervals) as [$from, $to, $active]) {
                $outsideToday += $this->Overlap($from, $to, $today, $now);
                $outsideWeek += $this->Overlap($from, $to, $weekStart, $today);
                if ($to > $now - 86400) {
                    $segments[] = [max($from, $now - 86400), $to, $active];
                }
            }
            $average = (int) round($outsideWeek / 7 / 60);
            $this->SetValueIfChanged('PetOutings_' . $id, $outings);
            $this->SetValueIfChanged('PetOutside_' . $id, (int) round($outsideToday / 60));
            $this->SetValueIfChanged('PetOutsideAverage_' . $id, $average);
            $this->SetValueIfChanged('PetLongest_' . $id, (int) round($longest / 60));
            $this->SetValueIfChanged('PetFirstOut_' . $id, $firstOut);
            $this->SetValueIfChanged('PetLastIn_' . $id, $lastIn);
            $statistics[(string) $id] = ['outings' => $outings, 'outside' => (int) round($outsideToday / 60), 'average' => $average, 'segments' => $segments,
                'longest'                          => (int) round($longest / 60), 'firstOut' => $firstOut, 'lastIn' => $lastIn,
                'looked'                           => $statistics[(string) $id]['looked'] ?? 0];
        }
        $this->UpdateTimeline($household, $pets, $statistics, $today);
        $this->WriteAttributeString('Statistics', (string) json_encode($statistics));
        $this->WriteAttributeInteger('LastStatistics', $now);
    }

    /**
     * Timeline of today: "looked through" per pet (movement direction 0) and unknown animals
     * (movement without chip or timeline type 7 "unknown movement of the flap").
     */
    private function UpdateTimeline(int $household, array $pets, array &$statistics, int $today): void
    {
        // the cloud returns ~25 entries per page -> page back to the start of the day (max. 8 pages)
        $events = [];
        for ($page = 1; $page <= 8; $page++) {
            $result = $this->Api('GET', '/api/timeline/household/' . $household . '?page_size=100&page=' . $page);
            if ($result['code'] !== 200) {
                $this->SendDebug('Timeline', 'HTTP ' . $result['code'], 0);
                if ($page === 1) {
                    return;
                }
                break;
            }
            $rows = $result['data']['data'] ?? [];
            $events = array_merge($events, $rows);
            $last = end($rows);
            if ($rows === [] || $last === false || (int) strtotime((string) ($last['created_at'] ?? '')) < $today) {
                break;
            }
        }
        $tagToPet = [];
        $looked = [];
        foreach ($pets as $pet) {
            $tagToPet[(int) $pet['tag']] = (int) $pet['id'];
            $looked[(int) $pet['id']] = 0;
        }
        $unknown = 0;
        $unknownLast = 0;
        foreach ($events as $event) {
            $time = (int) strtotime((string) ($event['created_at'] ?? ''));
            if ($time < $today) {
                continue;
            }
            $stranger = (int) ($event['type'] ?? -1) === 7;
            foreach ($event['movements'] ?? [] as $movement) {
                $petId = $tagToPet[(int) ($movement['tag_id'] ?? 0)] ?? 0;
                if (empty($movement['tag_id'])) {
                    $stranger = true;
                } elseif ($petId > 0 && (int) ($movement['direction'] ?? -1) === 0) {
                    $looked[$petId]++;
                }
            }
            if ($stranger) {
                $unknown++;
                $unknownLast = max($unknownLast, $time);
            }
        }
        foreach ($looked as $petId => $count) {
            $this->SetValueIfChanged('PetLooked_' . $petId, $count);
            if (isset($statistics[(string) $petId])) {
                $statistics[(string) $petId]['looked'] = $count;
            }
        }
        $this->MaintainVariable('UnknownToday', $this->Translate('Unknown animals today'), VARIABLETYPE_INTEGER, 'SUREFLAP.Count', 6, true);
        $this->MaintainVariable('UnknownLast', $this->Translate('Unknown animal last seen'), VARIABLETYPE_INTEGER, '~UnixTimestamp', 7, true);
        $this->SetValueIfChanged('UnknownToday', $unknown);
        if ($unknownLast > 0) {
            $this->SetValueIfChanged('UnknownLast', $unknownLast);
        }
        $statistics['unknown'] = ['today' => $unknown, 'last' => $unknownLast > 0 ? $unknownLast : (int) $this->GetValueOrNull('UnknownLast')];
    }

    private function Overlap(int $from, int $to, int $start, int $end): int
    {
        return max(0, min($to, $end) - max($from, $start));
    }

    private function MergeIntervals(array $intervals): array
    {
        usort($intervals, static fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($intervals as $i) {
            $last = count($merged) - 1;
            if ($last >= 0 && $i[0] <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $i[1]);
                $merged[$last][2] = $merged[$last][2] || $i[2];
            } else {
                $merged[] = $i;
            }
        }
        return $merged;
    }

    private function Covered(array $segments, int $time): bool
    {
        foreach ($segments as $s) {
            if ($time >= $s[0] - 120 && $time <= $s[1]) {
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------- special lock periods (e.g. New Year's Eve fireworks)

    private function SpecialConfigured(): bool
    {
        $list = json_decode($this->ReadPropertyString('SpecialLocks'), true);
        foreach (is_array($list) ? $list : [] as $index => $row) {
            if ($this->SpecialActive((int) $index, $row)) {
                return true;
            }
        }
        return false;
    }

    /** Switched on: switch variable SpecialEnabled_<index> (visualization), otherwise "Active" of the form */
    private function SpecialActive(int $index, array $row): bool
    {
        $value = $this->GetValueOrNull('SpecialEnabled_' . $index);
        return $value === null ? (bool) ($row['Active'] ?? false) : (bool) $value;
    }

    /** One switch variable per period; a change of "Active" in the form is taken over into the variable. */
    private function MaintainSpecialSwitches(): void
    {
        $list = json_decode($this->ReadPropertyString('SpecialLocks'), true);
        $list = is_array($list) ? array_values($list) : [];
        $seen = json_decode($this->ReadAttributeString('SpecialSeen'), true) ?: [];
        $now = [];
        foreach ($list as $index => $row) {
            $ident = 'SpecialEnabled_' . $index;
            $name = trim((string) ($row['Name'] ?? '')) !== '' ? trim((string) $row['Name']) : $this->Translate('Special lock period');
            $new = !@$this->GetIDForIdent($ident);
            $this->MaintainVariable($ident, $this->Translate('Special lock period') . ' ' . $name, VARIABLETYPE_BOOLEAN, '~Switch', 60 + $index, true);
            $this->EnableAction($ident);
            $active = (bool) ($row['Active'] ?? false);
            if ($new || ($seen[$index] ?? null) !== $active) {
                $this->SetValue($ident, $active);
            }
            $now[$index] = $active;
        }
        for ($index = count($list); $index < 20; $index++) {
            $this->MaintainVariable('SpecialEnabled_' . $index, '', VARIABLETYPE_BOOLEAN, '', 0, false);
        }
        $this->WriteAttributeString('SpecialSeen', (string) json_encode($now));
    }

    /** "DD.MM. HH:MM" -> [day, month, hour, minute] or null */
    private function ParseDayTime(string $text): ?array
    {
        if (!preg_match('/^\s*(\d{1,2})\.(\d{1,2})\.?\s+(\d{1,2})[:.](\d{2})\s*$/', $text, $m)) {
            return null;
        }
        [$day, $month, $hour, $minute] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]];
        if (!checkdate($month, $day, 2024) || $hour > 23 || $minute > 59) {
            return null;
        }
        return [$day, $month, $hour, $minute];
    }

    /**
     * Current and next window of every active period (yearly, the end may be in the next year), sorted by start.
     * Each: key, name, from, to, mode (1 only in, 3 locked).
     */
    private function SpecialWindows(int $now): array
    {
        $list = json_decode($this->ReadPropertyString('SpecialLocks'), true);
        $result = [];
        foreach (is_array($list) ? $list : [] as $index => $row) {
            $start = $this->ParseDayTime((string) ($row['Start'] ?? ''));
            $end = $this->ParseDayTime((string) ($row['End'] ?? ''));
            if (!$this->SpecialActive((int) $index, $row) || $start === null || $end === null) {
                continue;
            }
            $mode = (int) ($row['Mode'] ?? 1) === 3 ? 3 : 1;
            $name = trim((string) ($row['Name'] ?? '')) !== '' ? trim((string) $row['Name']) : $this->Translate('Special lock period');
            $year = (int) date('Y', $now);
            for ($y = $year - 1; $y <= $year + 1; $y++) {
                $from = (int) mktime($start[2], $start[3], 0, $start[1], $start[0], $y);
                $to = (int) mktime($end[2], $end[3], 0, $end[1], $end[0], $y);
                if ($to <= $from) {
                    $to = (int) mktime($end[2], $end[3], 0, $end[1], $end[0], $y + 1);
                }
                if ($to > $now) {
                    $result[] = ['key' => $index . '@' . date('Y-m-d H:i', $from), 'name' => $name, 'from' => $from, 'to' => $to, 'mode' => $mode];
                    break;
                }
            }
        }
        usort($result, fn ($a, $b) => $a['from'] <=> $b['from']);
        return $result;
    }

    /**
     * Called after every update: warns before a period if a pet is outside, sets the flaps to "only in" (or locked)
     * when it starts, reports pets that come home, and restores the previous lock mode when it ends.
     * A lock mode changed by hand during the period is respected (not set again, not restored).
     */
    private function CheckSpecialLocks(array $devices, array $pets): void
    {
        $now = time();
        $lock = json_decode($this->ReadAttributeString('SpecialLock'), true) ?: [];
        $saved = $lock;
        $current = null;
        $next = null;
        foreach ($this->SpecialWindows($now) as $window) {
            if ($window['from'] <= $now) {
                $current = $current ?? $window;
            } elseif ($next === null) {
                $next = $window;
            }
        }
        $flaps = [];
        foreach ($devices as $device) {
            if (isset($device['lock'])) {
                $flaps[(int) $device['id']] = (int) $device['lock'];
            }
        }
        $outside = array_values(array_filter($pets, fn ($p) => (int) $p['where'] === 2));
        $names = implode(', ', array_column($outside, 'name'));

        // warning before the start (only if a pet is outside)
        $warning = $this->ReadPropertyInteger('SpecialWarning');
        if ($next !== null && $warning > 0 && $next['from'] - $now <= $warning * 60 && ($lock['warned'] ?? '') !== $next['key']) {
            $lock['warned'] = $next['key'];
            if ($outside !== []) {
                $this->Notify('warning', sprintf($this->Translate('%s still outside – from %s (%s) the cat flap only lets pets in'), $names, date('H:i', $next['from']), $next['name']), $next, $outside);
            }
        }

        // start
        if ($current !== null && ($lock['key'] ?? '') !== $current['key']) {
            $previous = ($lock['key'] ?? '') !== '' ? ($lock['previous'] ?? []) : [];
            foreach ($flaps as $id => $mode) {
                $previous[$id] = $previous[$id] ?? $mode;
            }
            $lock = ['key' => $current['key'], 'name' => $current['name'], 'from' => $current['from'], 'to' => $current['to'], 'mode' => $current['mode'],
                'previous' => $previous, 'done' => [], 'outside' => array_map(fn ($p) => (int) $p['id'], $outside), 'warned' => $lock['warned'] ?? ''];
            $text = sprintf($this->Translate('%s until %s: cat flap %s'), $current['name'], date('d.m. H:i', $current['to']), strtolower($this->Translate($current['mode'] === 3 ? 'Locked' : 'Only in')));
            $this->Notify('start', $text . ($outside !== [] ? ' – ' . sprintf($this->Translate('%s still outside'), $names) : ''), $current, $outside);
        }

        if ($current !== null) {
            foreach ($flaps as $id => $mode) {
                if (in_array($id, $lock['done'], true)) {
                    continue;
                }
                // "only in" is already given by "locked"
                if ($mode === $current['mode'] || ($current['mode'] === 1 && $mode === 3) || $this->SetLockMode($id, $current['mode'])) {
                    $lock['done'][] = $id;
                }
            }
            foreach ($pets as $pet) {
                $index = array_search((int) $pet['id'], $lock['outside'], true);
                if ($index !== false && (int) $pet['where'] === 1) {
                    unset($lock['outside'][$index]);
                    $lock['outside'] = array_values($lock['outside']);
                    $this->Notify('home', sprintf($this->Translate('%s is inside now (%s)'), $pet['name'], $current['name']), $current, [$pet]);
                }
            }
        } elseif (($lock['key'] ?? '') !== '') {
            // end: restore the previous lock mode where the flap is still in the special mode
            $restored = true;
            foreach ($lock['previous'] as $id => $mode) {
                $id = (int) $id;
                if (!isset($flaps[$id]) || !in_array($id, $lock['done'], true) || $flaps[$id] !== (int) $lock['mode'] || $flaps[$id] === (int) $mode) {
                    continue;
                }
                if (!$this->SetLockMode($id, (int) $mode)) {
                    $restored = false;
                }
            }
            if ($restored) {
                $window = ['key' => $lock['key'], 'name' => $lock['name'], 'from' => $lock['from'], 'to' => $lock['to'], 'mode' => $lock['mode']];
                $this->Notify('end', sprintf($this->Translate('%s ended: cat flap back to the previous lock mode'), $lock['name']), $window, $outside);
                $lock = ['warned' => $lock['warned'] ?? ''];
            }
        }

        if ($lock !== $saved) {
            $this->WriteAttributeString('SpecialLock', (string) json_encode($lock, JSON_UNESCAPED_UNICODE));
        }
        $active = $current !== null;
        if (($active || $this->SpecialConfigured()) && !@$this->GetIDForIdent('SpecialLock')) {
            $this->MaintainVariable('SpecialLock', $this->Translate('Special lock period active'), VARIABLETYPE_BOOLEAN, 'SUREFLAP.Active', 8, true);
        }
        $this->SetValueIfChanged('SpecialLock', $active);
    }

    /**
     * Message to the log and to the notification script of the user (optional).
     * Parameters of the script: EVENT (warning, start, home, end, login_failed, login_ok), TEXT, NAME (period), FROM, TO (timestamps), PETS (names), INSTANCE.
     */
    private function Notify(string $event, string $text, array $window, array $pets): void
    {
        $this->LogMessage($text, $event === 'login_failed' ? KL_ERROR : KL_NOTIFY);
        $script = $this->ReadPropertyInteger('NotifyScript');
        if ($script > 0 && IPS_ScriptExists($script)) {
            $names = implode(', ', array_column($pets, 'name'));
            IPS_RunScriptEx($script, ['EVENT' => $event, 'TEXT' => $text, 'NAME' => (string) ($window['name'] ?? ''), 'FROM' => (int) ($window['from'] ?? time()),
                'TO'                          => (int) ($window['to'] ?? time()), 'PETS' => $names, 'INSTANCE' => $this->InstanceID]);
        }
    }

    // ---------------------------------------------------------------- cloud

    private function Command(string $method, string $path, array $body, string $ident, $value): bool
    {
        // show the new state at once (tile + variable), the cloud confirms it within seconds
        $previous = $this->PatchState($ident, $value);
        $this->SetValueIfChanged($ident, $value);
        $this->UpdateTile();
        $result = $this->Api($method, $path, $body);
        if ($result['code'] < 200 || $result['code'] >= 300) {
            $this->PatchState($ident, $previous);
            if ($previous !== null) {
                $this->SetValueIfChanged($ident, $previous);
            }
            $text = $this->Translate('Command failed') . ' (' . $ident . '): ' . $this->ErrorText($result);
            $this->LogMessage($text, KL_ERROR);
            $this->WriteAttributeString('LastError', $text);
            $this->UpdateTile();
            echo $text;
            return false;
        }
        // keep the new value for up to 60 s until the cloud reports it (no jumping back)
        $pending = json_decode($this->ReadAttributeString('Pending'), true) ?: [];
        $pending[$ident] = ['value' => $value, 'until' => time() + self::PENDING_HOLD, 'since' => time()];
        $this->WriteAttributeString('Pending', (string) json_encode($pending));
        // read back quickly: async commands arrive at the device within seconds
        $this->WriteAttributeInteger('FastUntil', time() + self::FAST_POLL_DURATION);
        $this->SetTimerInterval('Update', self::FAST_POLL * 1000);
        $this->UpdateTile();
        return true;
    }

    /** Changes the cached state for one ident (tile), returns the previous value (null if unknown). */
    private function PatchState(string $ident, $value)
    {
        if ($value === null) {
            return null;
        }
        $state = json_decode($this->ReadAttributeString('State'), true) ?: [];
        $parts = explode('_', $ident);
        $id = (int) ($parts[1] ?? 0);
        $previous = null;
        if ($parts[0] === 'PetLocation') {
            foreach ($state['pets'] ?? [] as $i => $pet) {
                if ((int) $pet['id'] === $id) {
                    $previous = (int) $pet['where'];
                    $state['pets'][$i]['where'] = (int) $value;
                    if ($previous !== (int) $value) {
                        $state['pets'][$i]['since'] = time();
                    }
                }
            }
        } else {
            $field = ['Flap' => 'lock', 'Hub' => 'led'][$parts[0]] ?? null;
            foreach ($state['devices'] ?? [] as $i => $device) {
                if ((int) $device['id'] !== $id) {
                    continue;
                }
                if ($field !== null) {
                    $previous = $device[$field] ?? null;
                    $state['devices'][$i][$field] = (int) $value;
                } elseif ($parts[0] === 'PetMode') {
                    $previous = $device['petModes'][$parts[2] ?? ''] ?? null;
                    $state['devices'][$i]['petModes'][$parts[2] ?? ''] = (int) $value;
                } elseif ($parts[0] === 'Curfew' && isset($device['curfew'])) {
                    $previous = (bool) $device['curfew']['enabled'];
                    $state['devices'][$i]['curfew']['enabled'] = (bool) $value;
                }
            }
        }
        $this->WriteAttributeString('State', (string) json_encode($state, JSON_UNESCAPED_UNICODE));
        return $previous;
    }

    /** Cloud value, or the value of a command sent in the last 60 s that the cloud does not report yet. */
    private function Held(string $ident, $cloud)
    {
        if (!isset($this->pending[$ident])) {
            return $cloud;
        }
        $entry = $this->pending[$ident];
        if ($entry['until'] < time() || $entry['value'] == $cloud) {
            unset($this->pending[$ident]);
            return $cloud;
        }
        return is_bool($cloud) ? (bool) $entry['value'] : (int) $entry['value'];
    }

    private function Api(string $method, string $path, ?array $body = null): array
    {
        if ($this->ReadAttributeString('Token') === '') {
            $code = $this->Login();
            if ($code !== 200) {
                return ['code' => $code, 'data' => null, 'error' => $this->ReadAttributeString('LastError'), 'login' => true];
            }
        }
        $result = $this->Http($method, $path, $body, $this->ReadAttributeString('Token'));
        if ($result['code'] === 401) {
            // token expired -> one new login and retry
            $this->WriteAttributeString('Token', '');
            $code = $this->Login();
            if ($code !== 200) {
                return ['code' => $code, 'data' => null, 'error' => $this->ReadAttributeString('LastError'), 'login' => true];
            }
            $result = $this->Http($method, $path, $body, $this->ReadAttributeString('Token'));
        }
        return $result;
    }

    private function Login(): int
    {
        $body = ['email_address' => $this->ReadPropertyString('Username'), 'password' => $this->ReadPropertyString('Password'),
            'device_id'          => $this->ReadAttributeString('ClientId')];
        $result = $this->Http('POST', '/api/auth/login', $body, '');
        $token = (string) ($result['data']['data']['token'] ?? '');
        if ($result['code'] === 200 && $token !== '') {
            $this->WriteAttributeString('Token', $token);
            $this->SendDebug('Login', 'OK', 0);
            return 200;
        }
        $this->WriteAttributeString('LastError', $this->Translate('Login') . ': ' . $this->ErrorText($result));
        return $result['code'] === 200 ? 500 : $result['code'];
    }

    private function Http(string $method, string $path, ?array $body, string $token): array
    {
        $headers = [
            'Accept: application/json, text/plain, */*',
            'Content-Type: application/json;charset=utf-8',
            'Origin: https://surepetcare.io',
            'Referer: https://surepetcare.io/',
            'spc-client-type: react',
            'User-Agent: IPSymcon-SureFlapConnect/' . (IPS_GetLibrary('{48641670-3101-4D7C-B5E9-2177C0FA39DA}')['Version'] ?? '1')
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $host = trim($this->ReadPropertyString('ApiHost'));
        $url = (preg_match('#^https?://#', $host) ? rtrim($host, '/') : 'https://' . $host) . $path;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $this->SendDebug($method . ' ' . strtok($path, '?'), 'HTTP ' . $code . ($error !== '' ? ' ' . $error : '') . ' ' . substr((string) $raw, 0, 300), 0);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return ['code' => $code, 'data' => is_array($data) ? $data : null, 'error' => $error];
    }

    private function Failed(array $result): void
    {
        $failures = $this->ReadAttributeInteger('Failures') + 1;
        $this->WriteAttributeInteger('Failures', $failures);
        $text = $this->ErrorText($result);
        if (!($result['login'] ?? false)) {
            $this->WriteAttributeString('LastError', $text);
        }
        $status = ($result['login'] ?? false) && in_array($result['code'], [400, 401, 403], true) ? self::STATUS_LOGIN_FAILED : self::STATUS_CONNECTION;
        if ($failures === 1 || $status !== $this->GetStatus()) {
            $this->LogMessage($this->Translate('Sure Petcare cloud not reachable') . ': ' . $this->ReadAttributeString('LastError'), KL_WARNING);
        }
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
        // wrong credentials (e.g. password changed in the app): report once to the notification script
        if ($status === self::STATUS_LOGIN_FAILED && !$this->ReadAttributeBoolean('LoginReported')) {
            $this->WriteAttributeBoolean('LoginReported', true);
            $this->Notify('login_failed', $this->Translate('Login to the Sure Petcare cloud failed – password changed? Please enter the new credentials in the instance.')
                . ' (' . $this->ReadAttributeString('LastError') . ')', [], []);
        }
        // back off: interval, x2, x4 ... max 15 min (a wrong password must not hammer the cloud)
        $interval = min(self::MAX_BACKOFF, $this->Interval() * (2 ** min($failures - 1, 6)));
        $this->SetTimerInterval('Update', $interval * 1000);
        $this->UpdateTile();
    }

    private function ErrorText(array $result): string
    {
        if ($result['code'] === 0) {
            return $this->Translate('no connection') . ($result['error'] !== '' ? ' (' . $result['error'] . ')' : '');
        }
        $message = $result['data']['error']['message'] ?? $result['data']['message'] ?? '';
        if (is_array($message)) {
            $message = implode(', ', array_map('strval', $message));
        }
        return 'HTTP ' . $result['code'] . ($message !== '' ? ' – ' . $message : '');
    }

    private function Interval(): int
    {
        return max(30, $this->ReadPropertyInteger('UpdateInterval'));
    }

    /** Seconds without a successful update after which the data counts as outdated (3 missed polls, at least 5 min). */
    private function StaleAfter(): int
    {
        return max(self::STALE_MIN, 3 * $this->Interval());
    }

    private function SetNextTimer(): void
    {
        $fast = $this->ReadAttributeInteger('FastUntil') > time();
        $this->SetTimerInterval('Update', ($fast ? self::FAST_POLL : $this->Interval()) * 1000);
    }

    // ---------------------------------------------------------------- helpers

    private function BatteryPercent(float $voltage, int $product): int
    {
        $full = $this->ReadPropertyFloat('BatteryFull');
        $empty = $this->ReadPropertyFloat('BatteryEmpty');
        if ($product === self::PRODUCT_FEEDER || $product === self::PRODUCT_FELAQUA) {
            $full += 0.1;
            $empty += 0.1;
        }
        if ($full <= $empty) {
            return 0;
        }
        return (int) max(0, min(100, round(($voltage - $empty) / ($full - $empty) * 100)));
    }

    private function NormalizeTime(string $time): ?string
    {
        if (!preg_match('/^\s*(\d{1,2})[:.](\d{2})\s*$/', $time, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    private function LocalToUtc(string $time): string
    {
        return gmdate('H:i', (int) strtotime(date('Y-m-d') . ' ' . $time));
    }

    private function UtcToLocal(string $time): string
    {
        if ($this->NormalizeTime($time) === null) {
            return $time;
        }
        return date('H:i', (int) strtotime(gmdate('Y-m-d') . ' ' . $time . ' UTC'));
    }

    private function InWindow(string $lock, string $unlock): bool
    {
        $now = date('H:i');
        return $lock <= $unlock ? ($now >= $lock && $now < $unlock) : ($now >= $lock || $now < $unlock);
    }

    private function CurfewTime(string $ident, string $default): string
    {
        $value = $this->GetValueOrNull($ident);
        return is_string($value) && $this->NormalizeTime($value) !== null ? $value : $default;
    }

    private function StateDevice(int $id): ?array
    {
        foreach (json_decode($this->ReadAttributeString('State'), true)['devices'] ?? [] as $device) {
            if ((int) $device['id'] === $id) {
                return $device;
            }
        }
        return null;
    }

    private function GetValueOrNull(string $ident)
    {
        $id = @$this->GetIDForIdent($ident);
        return $id === false || $id === 0 ? null : GetValue($id);
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false || $id === 0) {
            return;
        }
        if ($this->GetValue($ident) !== $value || IPS_GetVariable($id)['VariableUpdated'] === 0) {
            $this->SetValue($ident, $value);
        }
    }

    private function RegisterProfiles(): void
    {
        $this->Associations('SUREFLAP.Location', VARIABLETYPE_INTEGER, 'Cat', [1 => ['Inside', 0x2ecc71], 2 => ['Outside', 0xf39c12]]);
        $this->Associations('SUREFLAP.Lock', VARIABLETYPE_INTEGER, 'Lock', [0 => ['Open', 0x2ecc71], 1 => ['Only in', 0x5ec8e5],
            2                                                                 => ['Only out', 0xf39c12], 3 => ['Locked', 0xe74c3c]]);
        $this->Associations('SUREFLAP.LED', VARIABLETYPE_INTEGER, 'Bulb', [0 => ['Off', -1], 1 => ['Dimmed', -1], 2 => ['Bright', -1]]);
        $this->Associations('SUREFLAP.PetMode', VARIABLETYPE_INTEGER, 'Cat', [2 => ['Outdoor pet', 0x2ecc71], 3 => ['Indoor pet', 0x5ec8e5]]);
        $this->Associations('SUREFLAP.Online', VARIABLETYPE_BOOLEAN, 'Network', [0 => ['Offline', 0xe74c3c], 1 => ['Online', 0x2ecc71]]);
        $this->Associations('SUREFLAP.Active', VARIABLETYPE_BOOLEAN, 'Clock', [0 => ['inactive', -1], 1 => ['active', 0xf39c12]]);
        $this->Profile('SUREFLAP.Minutes', VARIABLETYPE_INTEGER, 'Clock', ' min');
        $this->Profile('SUREFLAP.Count', VARIABLETYPE_INTEGER, 'Repeat', '×');
        $this->Profile('SUREFLAP.Signal', VARIABLETYPE_INTEGER, 'Intensity', ' dBm');
        $this->Profile('SUREFLAP.Voltage', VARIABLETYPE_FLOAT, 'Battery', ' V', 2);
    }

    private function Associations(string $name, int $type, string $icon, array $values): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        foreach ($values as $value => [$text, $color]) {
            IPS_SetVariableProfileAssociation($name, $value, $this->Translate($text), '', $color);
        }
    }

    private function Profile(string $name, int $type, string $icon, string $suffix, int $digits = 0): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, '', $suffix);
        if ($type === VARIABLETYPE_FLOAT) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
    }

    // ---------------------------------------------------------------- tile

    private function UpdateTile(): void
    {
        if ($this->ReadPropertyBoolean('ShowStatusTile') && @$this->GetIDForIdent('StatusTile')) {
            $this->SetValueIfChanged('StatusTile', $this->StatusTileHTML());
        }
        // photos only when they changed (they stay in the tile)
        $version = (string) $this->ReadAttributeInteger('PhotoVersion');
        $withPhotos = $this->GetBuffer('PhotosSent') !== $version;
        $this->SetBuffer('PhotosSent', $version);
        $this->UpdateVisualizationValue((string) json_encode($this->TileData($withPhotos), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Compact status tile (HTML box variable): round pet photos with a ring in the location colour, headline, flap, one row per pet. */
    private function StatusTileHTML(): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $state = json_decode($this->ReadAttributeString('State'), true) ?: [];
        $pets = array_values($state['pets'] ?? []);
        $flap = null;
        foreach ($state['devices'] ?? [] as $device) {
            if (isset($device['lock'])) {
                $flap = $device;
                break;
            }
        }
        $outside = array_values(array_filter($pets, fn ($p) => (int) $p['where'] === 2));
        $error = $this->GetStatus() >= 200;
        $lowBattery = $flap !== null && isset($flap['battery']) && $flap['battery'] <= 15;
        $offline = $flap !== null && !$flap['online'];
        $green = '#5fb37a';
        $orange = '#f0a33a';
        $red = '#e05a4f';
        $unknown = (json_decode($this->ReadAttributeString('Statistics'), true) ?: [])['unknown'] ?? ['today' => 0, 'last' => 0];
        $color = $error || $offline || $lowBattery || $unknown['today'] > 0 ? $red : ($outside === [] ? $green : $orange);

        // headline and sub line
        $sub = [];
        if ($unknown['today'] > 0) {
            $sub[] = '⚠ ' . $this->Translate('Unknown animal') . ' ' . date('H:i', (int) $unknown['last']) . ($unknown['today'] > 1 ? ' (' . $unknown['today'] . '×)' : '');
        }
        if ($pets === []) {
            $headline = $e($this->Translate('No data yet'));
        } elseif ($outside === []) {
            $headline = $e(count($pets) === 1 ? $pets[0]['name'] . ' ' . $this->Translate('inside') : $this->Translate('All inside'));
        } elseif (count($outside) === count($pets) && count($pets) > 1) {
            $headline = '<span>' . $e($this->Translate('All outside')) . '</span>';
        } else {
            $headline = $e(implode(', ', array_column($outside, 'name'))) . ' <span>' . $e($this->Translate('outside')) . '</span>';
        }
        if ($error) {
            $sub[] = $this->ReadAttributeString('LastError') !== '' ? $this->ReadAttributeString('LastError') : $this->Translate('Sure Petcare cloud not reachable');
        } elseif ($flap !== null) {
            $lock = [0 => 'Open', 1 => 'Only in', 2 => 'Only out', 3 => 'Locked'][$flap['lock']] ?? 'Open';
            $sub[] = $this->Translate('Flap') . ' ' . strtolower($this->Translate($lock));
            if (!empty($flap['curfew']['active'])) {
                $sub[] = $this->Translate('Curfew') . ' ' . $this->Translate('active');
            }
            $special = $this->SpecialRunning();
            if ($special !== null) {
                $sub[] = $special['name'] . ' ' . $this->Translate('until') . ' ' . date('H:i', (int) $special['to']);
            }
            if (isset($flap['battery'])) {
                $sub[] = $this->Translate('Battery') . ' ' . $flap['battery'] . ' %';
            }
            if ($offline) {
                $sub[] = $this->Translate('Offline');
            }
        }

        // photo stack (up to 3, the ones outside first) and one row per pet
        $order = $pets;
        usort($order, fn ($a, $b) => ((int) $b['where'] === 2) <=> ((int) $a['where'] === 2));
        $photos = $this->PetPhotos($pets);
        $stack = '';
        $shown = array_slice($order, 0, 3);
        foreach ($shown as $i => $pet) {
            $k = (int) $pet['where'] === 2 ? $orange : $green;
            $stack .= '<i class="sfs-p sfs-p' . (count($shown) === 1 ? 0 : $i + 1) . (count($shown) === 3 ? ' sfs-s3' : '') . '" style="--k:' . $k
                . ';background-image:url(' . $photos[(string) $pet['id']] . ')"></i>';
        }
        $statistics = json_decode($this->ReadAttributeString('Statistics'), true) ?: [];
        $list = '';
        foreach ($pets as $pet) {
            $in = (int) $pet['where'] !== 2;
            $k = $in ? $green : $orange;
            $since = $pet['since'] > 0 ? ' ' . date(date('Ymd', $pet['since']) === date('Ymd') ? 'H:i' : 'd.m. H:i', $pet['since']) : '';
            $s = $statistics[(string) $pet['id']] ?? null;
            $today = $s === null ? '' : '<small>' . (int) $s['outings'] . '× · ' . $e($this->Minutes((int) $s['outside'])) . '</small>';
            $list .= '<div class="sfs-ar" style="--k:' . $k . '"><span>' . $e($pet['name']) . $today . '</span>'
                . '<b>' . $e($this->Translate($in ? 'Inside' : 'Outside')) . $e($since) . '</b></div>';
        }

        $dark = '--fg:#eef2f6;--sub:#a3adb8;--card:#24272b';
        $light = '--fg:#1f2933;--sub:#5d6873;--card:#f4f6f9';
        $theme = $this->ReadPropertyInteger('TileTheme');
        $vars = '.sfs-pw{' . ($theme === 2 ? $light : $dark) . '}';
        if ($theme === 0) {
            $vars .= '@media (prefers-color-scheme: light){.sfs-pw:not(.sfs-vd){' . $light . '}}.sfs-pw.sfs-vl{' . $light . '}';
        }
        $css = '<style>'
            . 'html,body{margin:0;height:100%;background:transparent;font-family:"Segoe UI",Arial,sans-serif;overflow:hidden}'
            . '.sfs-pw{height:100%;min-height:120px;box-sizing:border-box;container-type:size;border:1px solid ' . $color . '55;border-radius:12px;color:var(--fg);overflow:hidden;'
            . 'background:radial-gradient(120% 80% at 50% 0%,' . $color . '29 0,transparent 60%),linear-gradient(160deg,var(--card),color-mix(in srgb,var(--card) 85%,#000))}'
            . '.sfs-pw *{box-sizing:border-box}'
            . '.sfs-px{height:100%;display:flex;align-items:center;justify-content:center;gap:clamp(12px,6cqmin,32px);padding:clamp(10px,6cqmin,22px)}'
            . '.sfs-st{position:relative;flex:none;width:min(30cqw,66cqh);aspect-ratio:1}'
            . '.sfs-p{position:absolute;width:64%;aspect-ratio:1;border-radius:50%;background:#333 center/cover no-repeat;'
            . 'border:clamp(3px,1.4cqmin,5px) solid var(--k);box-shadow:0 0 clamp(8px,4cqmin,18px) -2px var(--k),0 2px 6px rgba(0,0,0,.4)}'
            . '.sfs-p0{width:86%;left:7%;top:7%}.sfs-p1{left:0;top:0}.sfs-p2{right:0;bottom:0}'
            . '.sfs-s3{width:54%}.sfs-s3.sfs-p1{left:0;top:4%}.sfs-s3.sfs-p2{right:0;top:0;bottom:auto}.sfs-p3{width:54%;left:23%;bottom:0}'
            . '.sfs-pt{min-width:0;flex:1;max-width:28em;display:flex;flex-direction:column;gap:clamp(3px,1.8cqmin,7px)}'
            . '.sfs-ph{font-size:clamp(16px,min(6cqw,11cqh),40px);font-weight:700;line-height:1.1}.sfs-ph span{color:' . $color . '}'
            . '.sfs-ps{font-size:clamp(12px,min(3.8cqw,7cqh),24px);color:var(--sub)}'
            . '.sfs-ar{display:flex;align-items:center;gap:.5em;font-size:clamp(13px,min(4.6cqw,8.6cqh),30px);white-space:nowrap}'
            . '.sfs-ar span{overflow:hidden;text-overflow:ellipsis;display:flex;flex-direction:column;line-height:1.15}.sfs-ar small{font-size:.75em;color:var(--sub)}'
            . '.sfs-ar b{margin-left:auto;font-size:.82em;font-weight:600;border:1px solid var(--k);border-radius:1em;padding:.15em .65em;background:color-mix(in srgb,var(--k) 22%,transparent)}'
            . '@container (max-aspect-ratio:6/5){.sfs-px{flex-direction:column;justify-content:space-between;gap:3cqh;padding:5cqw 6cqw}.sfs-st{width:min(56cqw,34cqh)}.sfs-pt{width:100%;max-width:none;flex:1;justify-content:space-evenly}.sfs-ph{font-size:clamp(18px,10cqw,44px);text-align:center}.sfs-ps{font-size:clamp(13px,5.4cqw,24px);text-align:center}.sfs-ar{width:100%;font-size:clamp(14px,7cqw,30px)}}'
            . $vars
            . '</style>';

        return $css . '<div class="sfs-pw"><div class="sfs-px"><div class="sfs-st">' . $stack . '</div>'
            . '<div class="sfs-pt"><div class="sfs-ph">' . $headline . '</div>'
            . ($sub !== [] ? '<div class="sfs-ps">' . $e(implode(' · ', $sub)) . '</div>' : '')
            . $list
            . '</div></div></div>'
            . ($theme === 0 ? $this->ThemeScript('sfs-pw') : '');
    }

    /** All periods of the form for the tile: name, start, end (text), active (switched on), running, until, mode, valid */
    private function SpecialList(): array
    {
        $list = json_decode($this->ReadPropertyString('SpecialLocks'), true);
        $running = json_decode($this->ReadAttributeString('SpecialLock'), true) ?: [];
        $result = [];
        foreach (is_array($list) ? $list : [] as $index => $row) {
            $valid = $this->ParseDayTime((string) ($row['Start'] ?? '')) !== null && $this->ParseDayTime((string) ($row['End'] ?? '')) !== null;
            $isRunning = ($running['key'] ?? '') !== '' && strpos((string) $running['key'], $index . '@') === 0 && (int) ($running['to'] ?? 0) > time();
            $name = trim((string) ($row['Name'] ?? '')) !== '' ? trim((string) $row['Name']) : $this->Translate('Special lock period');
            $result[] = ['index' => (int) $index, 'name' => $name, 'start' => trim((string) ($row['Start'] ?? '')), 'end' => trim((string) ($row['End'] ?? '')), 'active' => $this->SpecialActive((int) $index, $row),
                'running'        => $isRunning, 'until' => $isRunning ? (int) $running['to'] : 0, 'mode' => (int) ($row['Mode'] ?? 1) === 3 ? 3 : 1, 'valid' => $valid];
        }
        return $result;
    }

    /** Running special lock period (name, to) or null */
    private function SpecialRunning(): ?array
    {
        $lock = json_decode($this->ReadAttributeString('SpecialLock'), true) ?: [];
        return ($lock['key'] ?? '') !== '' && (int) ($lock['to'] ?? 0) > time() ? ['name' => (string) $lock['name'], 'to' => (int) $lock['to']] : null;
    }

    private function Minutes(int $minutes): string
    {
        return $minutes >= 60 ? intdiv($minutes, 60) . ' h ' . sprintf('%02d', $minutes % 60) : $minutes . ' min';
    }

    /** Automatic design: follows the card/text colors that the tile visualization passes to HTML content, otherwise prefers-color-scheme. */
    private function ThemeScript(string $class): string
    {
        return '<script>(function(){var s=getComputedStyle(document.documentElement);'
            . 'function l(n){var v=s.getPropertyValue(n).replace(/[^0-9a-f]/gi,"");if(v.length<6){return -1;}'
            . 'v=v.length===8&&/^ff/i.test(v)?v.slice(2):v.slice(0,6);var c=parseInt(v,16);return 0.299*(c>>16)+0.587*(c>>8&255)+0.114*(c&255);}'
            . 'var b=l("--card-color"),f=l("--content-color");if(b<0){return;}'
            . 'document.querySelectorAll(".' . $class . '").forEach(function(e){e.classList.add(b<(f<0?128:f)?"sfs-vd":"sfs-vl");});})();</script>';
    }

    private function TileData(bool $withPhotos = false): array
    {
        $state = json_decode($this->ReadAttributeString('State'), true) ?: [];
        $statistics = json_decode($this->ReadAttributeString('Statistics'), true) ?: [];
        $pets = [];
        foreach ($state['pets'] ?? [] as $pet) {
            $s = $statistics[(string) $pet['id']] ?? [];
            $pets[] = $pet + ['outings' => $s['outings'] ?? null, 'outside' => $s['outside'] ?? null, 'average' => $s['average'] ?? null,
                'segments'              => $s['segments'] ?? [], 'longest' => $s['longest'] ?? null, 'firstOut' => $s['firstOut'] ?? 0,
                'lastIn'                => $s['lastIn'] ?? 0, 'looked' => $s['looked'] ?? 0];
        }
        $flaps = [];
        $hub = null;
        foreach ($state['devices'] ?? [] as $device) {
            unset($device['curfewRaw']);
            if ((int) $device['product'] === self::PRODUCT_HUB) {
                $hub = $device;
            } elseif (isset($device['lock']) || isset($device['battery'])) {
                $flaps[] = $device;
            }
        }
        $translations = [];
        foreach (['Inside', 'Outside', 'since', 'Outings today', 'Outside today', 'Ø 7 days', 'Open', 'Only in', 'Only out', 'Locked',
            'Battery', 'Online', 'Offline', 'Curfew', 'active', 'off', 'Updated', 'Hub LED', 'Off', 'Dimmed', 'Bright', 'min', 'h',
            'Sure?', 'Indoor pet', 'No data yet', 'Correct location', 'Last 24 h', 'now', 'Longest outing today', 'Keep inside', 'Let out again', 'First out', 'Last in',
            'looked through', 'Data outdated', 'Unknown animal', 'today', 'until', 'Special lock periods', 'Active', 'Inactive', 'Running until', 'Invalid time', 'Locked', 'Switch on', 'Switch off'] as $text) {
            $translations[$text] = $this->Translate($text);
        }
        return ['pets' => $pets, 'flaps' => $flaps, 'hub' => $hub, 'last' => (int) ($state['time'] ?? 0), 'stale' => $this->StaleAfter(), 'status' => $this->GetStatus(),
            'error'    => $this->GetStatus() === IS_ACTIVE ? '' : $this->ReadAttributeString('LastError'), 'now' => time(),
            'theme'    => $this->ReadPropertyInteger('TileTheme'), 't' => $translations,
            'photos'   => $withPhotos ? $this->PetPhotos($state['pets'] ?? []) : null,
            'unknown'  => $statistics['unknown'] ?? ['today' => 0, 'last' => 0], 'special' => $this->SpecialRunning(), 'specials' => $this->SpecialList()];
    }
}
