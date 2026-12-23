# SureFlap Connect for IP-Symcon

Integration of **Sure Petcare** devices (SureFlap Microchip Cat Flap Connect, Pet Door Connect, Hub, Feeder Connect, Felaqua Connect)
via the Sure Petcare cloud – with statistics per pet and a tile. **Deutsch:** [README.de.md](README.de.md)

![Tile](docs/tile-dial.png)

![Status tile](docs/status-tile.png)

| Module | Purpose |
|---|---|
| **SureFlap Connect** | one Sure Petcare account (household); creates variables for all devices and pets; the instance is a tile |

## Features

* Pets: location (inside / outside, can be corrected), since when, **outings today, time outside today, average per day (7 days)**
* Flap: lock mode (open / only in / only out / locked), **curfew** (on/off, lock and unlock time in local time), curfew active
* Microchip Cat Flap Connect: **indoor / outdoor pet** per pet (indoor pets are not let out)
* Battery in % (voltage based, thresholds adjustable) and voltage, online state, signal strength
* Hub: LED (off / dimmed / bright), online state
* Tile (HTML-SDK): per pet the day as a 24-hour dial around the photo (orange outside, green inside, needle = now, times of every change around the dial), figures beside it, button "Keep inside" per pet; flap with lock mode buttons, battery symbol, curfew. Commands show at once.
* Optional compact **status tile** (HTML box variable "Status tile", for the main page): round pet photos with a ring in the location colour, who is outside, flap mode, battery, one row per pet
* **Pet photos**: own photo per pet (form → "Photos of the pets", any number of pets), otherwise the photo of the Sure Petcare app, otherwise a placeholder
* Robust cloud access: token renewal on HTTP 401, back-off on errors (max. 15 min), fast read-back after commands,
  instance status for missing credentials / failed login / no connection
* **Warning "data outdated"** (from 1.14) in the tile if no update succeeded for 3 update intervals (at least 5 min) – also as a notice in
  the announcement interface
* **Hidden pets** (e.g. a deceased pet): name or pet ID in the form → "Hidden pets"; no tile, statistics, notifications
  or hand-over to other modules any more, existing variables are kept
* **Warning on login failure** (from 1.17, e.g. password changed in the app): once an error in the log and `$_IPS['EVENT']` = `login_failed`
  to the notification script, `login_ok` as soon as the login works again
* **Special lock periods** (e.g. New Year's Eve fireworks): every year in the given period the flap only lets pets in (or is locked);
  warning before the start if a pet is outside, message when it is home, previous lock mode restored at the end (see below)
* Takes over the variables of the old module *SurePetcare* (object IDs, links and archive stay)

Tested with: Microchip Cat Flap Connect (product 6) + Hub. Pet Door Connect, Feeder and Felaqua: battery, online state and lock mode
are read the same way, but untested.

## Requirements

* Symcon 7.1 or newer
* Sure Petcare account (the one of the app) with a hub set up

## Configuration

| Property | Default | Description |
|---|---|---|
| E-mail address / Password | – | Sure Petcare account |
| Update interval | 60 s | devices and pets (one request) |
| Statistics interval | 300 s | outings per pet (one request per pet); also immediately after a pet passed the flap |
| Battery full / empty | 6.1 V / 5.1 V | linear in between |
| API host | app-api.production.surehub.io | |
| Special lock periods | "Silvester" 31.12. 18:00 – 01.01. 01:00, only in, **inactive** | list: active, name, start and end "DD.MM. HH:MM" (yearly, the end may be in the next year), lock mode only in / locked |
| Warn before the start | 60 min | message if a pet is outside, 0 = off |
| Notification script | – | own script for the messages (see below) |

### Special lock periods (e.g. New Year's Eve fireworks)

* At the start every flap is set to the lock mode of the period (only in: pets that are still outside can come home, but nobody goes out).
  A flap that is already locked stays locked.
* Checked at every update: after a restart or a cloud outage at the start time the flap is set as soon as possible; a failed command is repeated.
* A lock mode changed by hand during the period is kept and not restored at the end.
* At the end the previous lock mode is restored. Variable `SpecialLock` = period running; the status tile shows "🎆 <name> until <time>".
* Switch on/off also in the visualization: switch variable `SpecialEnabled_<n>` per period (n = row, from 0) and the tile, which lists every period
  as running / active / inactive (tap to switch). Changing "Active" in the form overrides the switch.
  Switching off a running period ends it at once (previous lock mode restored).
* Messages go to the log and – if selected – to the notification script with `$_IPS['EVENT']` = `warning` (before the start, pet outside),
  `start`, `home` (a pet that was outside at the start is inside now), `end`, and `$_IPS['TEXT']`, `NAME`, `FROM`, `TO`, `PETS`, `INSTANCE`.
  The same script also receives `login_failed` (wrong credentials, once) and `login_ok` (login works again); `NAME` and `PETS` are empty then.

## Variables (idents)

| Ident | Type | Description |
|---|---|---|
| `PetLocation_<pet>` | int | 1 inside, 2 outside (action: correct location) |
| `PetSince_<pet>` | int | timestamp of the last passage |
| `PetOutings_<pet>`, `PetOutside_<pet>`, `PetOutsideAverage_<pet>` | int | outings today, minutes outside today, Ø minutes per day over the last 7 days |
| `PetLongest_<pet>`, `PetFirstOut_<pet>`, `PetLastIn_<pet>`, `PetLooked_<pet>` | int | longest outing today (min), first out / last in today (time), looked through without passing today |
| `UnknownToday`, `UnknownLast` | int | unknown animals at the flap today, last time (movement without registered chip) |
| `Flap_<device>` | int | lock mode 0–3 (action) |
| `Curfew_<device>`, `CurfewLock_<device>`, `CurfewUnlock_<device>`, `CurfewActive_<device>` | bool/string | curfew (action), times "HH:MM" local |
| `PetMode_<device>_<pet>` | int | 2 outdoor pet, 3 indoor pet (action) |
| `Battery_<device>`, `Voltage_<device>`, `Connection_<device>`, `Signal_<device>` | | battery %, V, online, dBm |
| `Hub_<device>` | int | LED 0 off, 1 dimmed, 2 bright (action) |
| `SpecialLock` | bool | special lock period running |
| `SpecialEnabled_<n>` | bool | period n switched on (action) |

## PHP functions

```php
SUREFLAP_Update(int $InstanceID): bool
SUREFLAP_SetLockMode(int $InstanceID, int $DeviceID, int $Mode): bool          // 0..3
SUREFLAP_SetCurfew(int $InstanceID, int $DeviceID, bool $Enabled, string $Lock, string $Unlock): bool  // "22:00", "06:00"
SUREFLAP_SetPetMode(int $InstanceID, int $DeviceID, int $PetID, int $Mode): bool  // 2 outdoor, 3 indoor
SUREFLAP_SetPetLocation(int $InstanceID, int $PetID, int $Location): bool    // 1 inside, 2 outside
SUREFLAP_SetHubLED(int $InstanceID, int $DeviceID, int $Mode): bool          // 0 off, 1 dimmed, 2 bright
SUREFLAP_GetState(int $InstanceID): string                                   // JSON
SUREFLAP_SetPetPhoto(int $InstanceID, int $PetID, string $Image): string     // base64 JPG/PNG/WebP, "" = remove
SUREFLAP_MigrateLegacy(int $InstanceID, int $OldInstanceID): string
SUREFLAP_GetAnnouncement(int $InstanceID, string $Context): string           // announcement interface v1 (from 1.10)
```

`SUREFLAP_GetAnnouncement` is meant for announcement modules (e.g. "Info Announcements") and returns JSON
`{"version":1,"source":…,"items":[{"topic","text","severity","reason"}]}`: per pet inside / outside since (info,
severity 2 = alert if outside while a curfew or special lock period is active or the flap only lets in), battery at 20 %
or less, devices offline and no update for 3 polling intervals / at least 5 min (1 = notice), unknown animals today (info). `Context` (morning, noon, evening, now) is not evaluated.

## Notes

* The Sure Petcare cloud API is not documented officially; it is the API of the Sure Petcare web app.
  The flap reports a passage to the cloud with a delay of a few seconds up to ~30 s.
* Curfew times are stored in UTC by the cloud; the module converts with the current UTC offset of Symcon.

## Changelog

* 1.17 – warning on login failure (e.g. password changed): error in the log and events `login_failed` / `login_ok` for the notification script
* 1.16 – hidden pets (e.g. deceased pets)
* 1.15 – fix statistics for an outing that is open for days: "outside today" was counted twice and "last in today" jumped to the time of every statistics run
* 1.14 – warning "Data outdated" in the tile and in `GetAnnouncement` when there was no successful update for 3 polling intervals (at least 5 min); fix: "since" durations in the tile now keep running between updates

* 1.10 – announcement interface `SUREFLAP_GetAnnouncement` for announcement modules

* 1.9 – special lock periods in the tile (running / active / inactive, tap to switch on/off) and as switch variables in the visualization
* 1.8 – special lock periods (e.g. New Year's Eve fireworks): yearly period with lock mode only in / locked, warning if a pet is outside, message when it is home, previous lock mode restored, notification script
* 1.7 – larger dial, times of the changes (out / in) in light grey around the dial, hour numbers inside
* 1.6 – new tile design: the day as a 24-hour dial around the pet photo (orange outside, green inside, needle = now), figures beside it, button "Keep inside" per pet; fix: an outing over midnight no longer counts twice (first out 0:00)
* 1.5 – commands show at once in tile and variable (held 60 s until the cloud confirms, no jumping back), immediate feedback on tap, battery symbol
* 1.4 – label "Longest outing today", taller timeline for today 0:00–24:00 with 3-hour marks and a now line
* 1.3 – unknown animals at the flap (count today, last time, red notice in tile and status tile), looked through without passing, longest outing, first out / last in today
* 1.2 – larger texts: the text on the photo cards grows with the card, status tile fills tall tiles
* 1.1 – tile with photo cards per pet, compact status tile (HTML box variable), pet photos (own / Sure Petcare app / placeholder), fix: time outside today counted old open records
* 1.0 – first version

## Donation

If you like the module and want to say thanks, I'd be happy about a small donation – completely voluntary, with no claim to anything in return or to support.

[☕ Donate via PayPal](https://www.paypal.com/donate/?hosted_button_id=ZKZCWLUTWKTCQ)

## License

Free for private, non-commercial use: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) (attribution, non-commercial, share alike). Commercial use only by arrangement with the author. Versions released before this change remain available under the MIT License.
