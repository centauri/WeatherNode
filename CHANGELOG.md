# Changelog

All notable changes to this project will be documented in this file.

---

## [2027.01.1] - 2027-01-02

- Fix stations that send a `clientraw.txt`, such as Weather Display, showing sensors that do not exist, thanks to @svalkaer. Weather Display writes a fixed number for a missing sensor, such as -100 °C or 255 °C. Those were saved as real readings of the extra temperature, extra humidity and soil sensors. The update also removes the ones that were already saved, so you get no warning that these sensors failed (#211)
- Fix `clientraw.txt` values that are a text, such as `--`, being saved as 0. The average wind direction now also uses the 10 minute average, when the file has one (#211)
- Fix the wind gust of a `clientraw.txt` station staying too high. It was the highest gust of the last hour, so a gust stayed on screen for an hour, and a gust from before midnight could count for the next day. It is now a gust of the last 10 minutes at most. The highest gust of the day still counts a peak between two readings
- If you install by hand, run `php artisan migrate` after updating. Docker and the built-in updater run migrations for you

## [2027.01.0] - 2027-01-02

- New: show lightning from a second station. An Additional Sensor Feed can now fill the lightning distance, the time of the last strike and the number of strikes, when your primary station has no lightning sensor. For example an Ecowitt gateway with a WH57 next to a Davis station: enter the Ecowitt cloud keys and MAC address, add a feed of type **Ecowitt Cloud API** under Settings → Additional Sensor Feeds, click **Discover sensors**, turn off the sensors you do not want, and save. If you already have such a feed, set its lightning sensors to **Fill main station slot** and save it again (#186)
- Fix the time of the last lightning strike being hours off when the server does not run on UTC
- Fix the release ZIP holding a log file, compiled pages and a diagnostics report from the test run on GitHub. If you unpacked the ZIP over your site by hand, that log replaced your own `storage/logs/laravel.log`
- Fix pages with a language in the address. `/en-us/aviation` gave a 404, `/en-us/pollen` and `/en-us/noise` opened the Air Quality tab, and a day in the history or an airport could not be opened. The menu now also highlights the current page there
- Fix Sky Events on the dashboard showing texts such as "New Moon hint" instead of the explanation
- Fix the direction of the sun on the astronomy page. It was off by 180 degrees whenever the sun was in the south, so around noon it could show north
- Fix a Dutch sentence under the ISS passes in every language. It is now translated
- Fix JavaScript errors on the dashboard from the pressure chart
- Fix the ISS and Tiangong passes on the astronomy page. Without an N2YO key they were random times, and with a key the time was when the station rises, often minutes before you can see it. WeatherNode now calculates the passes from free orbit data of CelesTrak, so no key is needed. A pass is marked as visible when the sky is dark at your station and the sun still lights the space station. Without recent orbit data, N2YO is used if you have a key. If not, the page shows no times
- Fix the current position of the ISS. It could be up to an hour old, and the free source it came from now puts the ISS in the wrong place. The position of Tiangong now also works without an N2YO key
- Fix pass times using the timezone of the server instead of your station
- Fix the region list of the UK Met Office warnings. Seven regions gave "Connection Failed", two had the wrong name ("South West England" showed the warnings for London and the South East, and "South Wales" those for the South West), and North East England was missing. The update changes a saved region to the right one where it can. If you use the Met Office, check your region once under Settings → Weather Alerts (#205)
- Fix the rain total of a day disappearing when the rain sensor missed the last reading before midnight, for example with Netatmo. A missing temperature could also change the lowest temperature of the day, and made the fetch fail. To get a day back that lost its rain, run `php artisan weather:summarize 2027-01-01` with the date of that day (#208)
- If you install by hand, run `php artisan migrate` after updating. Docker and the built-in updater run migrations for you

## [2026.12.1] - 2026-12-31

- New: Additional Sensor Feeds under Settings → Additional Sensor Feeds. Add sensors from WeeWX or another source next to your primary live data source, without a second station and without overwriting the primary readings. A feed can be a JSON push, a JSON file WeatherNode fetches, a local file such as `realtime.txt`, a Wunderground or Ecowitt upload, or one of the supported cloud sources. **Discover sensors** lists what a feed sends. Each sensor can fill an empty main station slot, a free extra channel with its own label, or the More Sensors card. Values that are too old are left out, also when a source keeps serving its last file. The admin dashboard shows whether each feed is receiving data. [docs/WEEWX.md](https://github.com/centauri/WeatherNode/blob/v2026.12.1/docs/WEEWX.md) explains how to send WeeWX extra sensors such as `extraTemp1` and `extraHumid1` (#181)
- New API endpoint `POST /api/sensors/push/{token}` takes JSON readings for an Additional Sensor Feed (#181)
- Extra humidity channels (`humidity_1` to `humidity_8`) now show on the Extra Sensors card, next to the temperature of the same channel
- Changed: the Ecowitt receiver (`/api/ecowitt/receive`) now only accepts uploads when Ecowitt push is the primary live data source, or when the upload uses the address of an Ecowitt push Additional Sensor Feed. Other uploads get HTTP 403. Before, uploads were saved even when another live data source was picked, which added extra readings next to the primary ones. If your Ecowitt console still uploads after you switched sources, turn off the upload, or add it as an Additional Sensor Feed and use the address that feed shows
- Fix Docker showing pages of the previous version after an upgrade. Compiled pages are kept in the storage volume, and an old one could stay in use when it was newer than the files in the new image. The container now clears them on every start
- Fix the missing degree symbol on the history and statistics pages, thanks to @rikwijnen (#185, #190)
- Fix the default river stations showing up when you only added your own station (#184)
- Fix Sky Events listing moon phases a day early in the evening. Each phase now has the date it falls on at the station, whatever the time of your visit (#180)
- Fix a space before the colon after "Location" in the Dutch and German footer, thanks to @rikwijnen (#191, #192)
- Fix WeatherLink Cloud v2 returning no data for Davis stations that upload through a data logger, such as a Weather Envoy with the WeatherLink software, thanks to @svalkaer. Test Connection now also says so when WeatherLink answers with sensors WeatherNode does not know (#188)
- Fix history, day totals and the dashboard using the day of the server instead of the day at your station, thanks to @rikwijnen. Times on the history pages now follow the timezone in your station settings, also for older readings. Rain is no longer counted again on the next dry day, and the dashboard no longer starts the day without values. The daily summary now runs just after midnight at the station. You do not need to change `APP_TIMEZONE` for this, but do check that the timezone in your station settings is right (#193)
- Fix stations that send a file, such as Cumulus `realtime.txt` or `clientraw.txt`, showing as offline when the server runs in another timezone. The time in the file is now read as local time at the station (#193)
- New: repair old day totals. Totals saved by older versions can be wrong when the server and your station are in different timezones. The admin area shows a message when this can apply to you. Go to Settings → History, check your history, look at what would change and then choose **Repair history**. The check changes nothing, days from another source such as Weather Underground stay as they are, and **Undo repair** puts the old values back. `php artisan weather:repair-days` does the same (`--dry-run` to look, `--undo` to go back). All-time and yearly records are not changed (#193)
- Fix the whole admin area giving a server error on shared hosting with SQLite, when the host limits PHP to its own folders (`open_basedir`)
- Fix the one-click update leaving the site in maintenance mode when the host stops it halfway because of a short PHP time limit. The update is now unpacked before the site goes into maintenance mode, and asks for more time where the host allows it. This works from the next update on, because an update is done by the version you already have. If it happens now, run `php artisan up` or delete `storage/framework/down`
- The installation guides now say that PHP 8.4.1 or newer is needed. They said 8.2, but every release so far needs PHP 8.4, and since 2026.12.0 that is 8.4.1. The site does not start on an older version
- Fix the app on your phone's home screen being called "WeatherNode" instead of the name of your station, thanks to @rikwijnen. If you update by uploading files, delete the old `public/manifest.json` on your server, or the old name stays (#182, #189)
- Fix `/robots.txt` giving a 404 in Docker, so search engines did not follow its rules. If you copied the nginx example from the deployment guide, your site has the same problem. Change the `/robots.txt` line to the one that is now in [DEPLOYMENT.md](https://github.com/centauri/WeatherNode/blob/v2026.12.1/DEPLOYMENT.md)
- If you install by hand, run `php artisan migrate` after updating. Docker and the built-in updater run migrations for you

## [2026.12.0] - 2026-12-04

- Fix NASA GIBS satellite imagery showing white blocks over the map when `VIIRS_SNPP` tiles return 404. Replaced the broken opaque-white error tile with a transparent PNG, fixed the Leaflet `tileerror` handler, and added automatic fallback to `VIIRS_NOAA20` (True Color) and `MODIS_Aqua` (IR Night) before falling back to `TIME=default` (#179)
- Add standalone DWD (Deutscher Wetterdienst) radar tab, additional radar card, and `DWD` radar / dashboard widget provider option (`radfilm_brd_akt.gif` / `rad_brd_akt.jpg`) alongside RainViewer, KNMI, and Buienradar (#107)
- Show region-specific forecast sources (`KNMI HARMONIE via Open-Meteo`, `Environment Canada`, and `AEMET`) as disabled/greyed-out options labelled `(outside station coverage)` in Settings → Forecast when the station is outside their coverage area, while continuing to reject out-of-coverage selections server-side (#177)
- Add DWD (Deutscher Wetterdienst) pollen forecast (`s31fg.json`, no API key required, 27 German regions, 8 pollen species) as an opt-in source under Settings → Pollen Forecast, enriching risk levels and species breakdown alongside Open-Meteo (#107)
- Add DWD (Deutscher Wetterdienst) weather warnings (`warnings.json`, no API key required) as a selectable alert source under Settings → Weather Alerts with federal state (`Bundesland`), district/city name, and 9-digit WarnCell ID filtering, plus accurate per-source alert badges (#107)
- Add DWD (Deutscher Wetterdienst) 2-hour 1×1 km radar nowcast (`Radar_rv_product_1x1km_ger` via `maps.dwd.de` GeoServer WMS, no API key required) as a regional future-frames provider covering Germany and Central Europe (#172)
- Fix KNMI WMS radar nowcast frames showing broken images or disappearing mid-animation. Timestamps are now sent in UTC (`Z`) and clamped to KNMI's advertised `GetCapabilities` horizon (KNMI ADAGUC ignores local offsets like `+01:00`/`+02:00`), frames are routed through the local disk-caching proxy (`/api/radar/future-image`), the 2-hour nowcast map renders frame 0 as soon as it loads, and an optional free KNMI Data Platform WMS API key can now be saved under Settings → Rain Radar or Satellite Imagery for a dedicated quota instead of the shared anonymous pool
- New forecast source: KNMI HARMONIE via Open-Meteo, for stations in the KNMI Europe coverage area. No API key. The first ~60 hours are HARMONIE; later days are Open-Meteo's ECMWF IFS blend past that horizon (#77)
- Fix AEMET forecasts failing when AEMET returns ISO-8859-15 encoded JSON payloads (#165)
- Fix a setting changed in the admin keeping its old value for up to an hour in Docker. `php artisan` in the container now runs as the web server's user, and settings are read from the database, so a cache file the web server cannot delete can no longer hide the saved value (#120)
- Security fix: the Docker image now runs PHP 8.4.28 and Laravel 12.75.0. This closes the critical Laravel login bypass CVE-2026-114509, where a non-text API token could be accepted
- New Layout choice under Menu on the public site: Standard, Compact (smaller spacing and type on every page) or Dashboard. Dashboard is a kiosk view for a TV or tablet: it hides the header, menus and footer, packs and scales the tiles to fill one screen (scrolling only when they would get too small to read), keeps the screen awake and has a Fullscreen button. Each device can untick tiles under Menu → Dashboard tiles to show fewer, bigger tiles, and Arrange tiles turns the view into a free grid where tiles can be dragged anywhere and resized. Open `/?layout=dashboard` on the device to start it. The station owner can set Standard or Compact as the default under Settings → Appearance
- The station owner can save the arranged dashboard as the station layout from the public dashboard menu. Visitors who switch to Dashboard and have not arranged this browser see that layout. Settings → Appearance can hide it again. A second switch turns off rearranging, so every visitor sees the station layout. A visitor arrangement stays in that browser and replaces the station layout while rearranging is allowed
- If you install by hand, run `composer install` and `php artisan migrate` after updating. Docker and the built-in updater run migrations for you

## [2026.10.3] - 2026-10-21

- Security fix: the Docker image now runs PHP 8.4.27, which fixes PHP2Shell (CVE-2026-109618 and CVE-2026-109619). These critical bugs let an attacker run code on the server without logging in. Update now. If you install by hand, update PHP itself to 8.5.12, 8.4.27, 8.3.36 or 8.2.35 or newer
- New AI rephrase provider: Anthropic (Claude), using the Claude API directly. The default model is Claude Haiku 4.5 (#163)
- German translation updates, thanks to @Trashwarez (#162)
- If you install by hand, run `composer install` after updating, because the Claude provider adds a package

## [2026.10.2] - 2026-10-16

- New live data source: WeatherLink Live on your own network, read every minute. Set its IP address on the WeatherLink page and pick it on the Live Data page (#158)
- Estonian river gauges, sea level, waves and sea temperature from Keskkonnaagentuur, thanks to @soend (#151, #153)
- Fix stations on Weather Underground, the WeatherLink cloud, Ambient, WeatherFlow and Netatmo showing Offline while data came in. These upload every 5 to 10 minutes, so they now count as stale after 20 minutes (#156)
- The same cloud upload is no longer stored again every minute, and cloud readings are saved in the right time zone on sites outside UTC
- Fix the language and units menus sending you to port 80 behind a port mapping, such as Unraid's login page
- Fix the Sun & Moon card going Offline every hour. The Docker scheduler now runs `schedule:work`, which no longer skips minutes, thanks to @soend (#150)
- The satellite map keeps yesterday's image until today's is ready, thanks to @baldomax (#152)
- German translation updates, thanks to @Trashwarez (#154, #155, #160)
- If you install by hand, run `php artisan migrate` after updating. Docker and the built-in updater do this for you

## [2026.10.1] - 2026-10-07

- New live data source: Netatmo. Read your own Netatmo station, or a public station you marked as favorite on weathermap.netatmo.com, so it works without Netatmo hardware too. Connect it on the new Netatmo settings page with a free app from dev.netatmo.com
- New live data source: Wunderground upload (push). WeeWX, Meteobridge and many consoles can now upload straight to WeatherNode at `/api/wu/receive`. The Live Data Source page shows the address, the station key, the last upload and the WeeWX settings to copy
- New guide for connecting more than 70 station models through WeeWX
- The admin dashboard card now shows the live data source you use, not always Ecowitt. It shows whether data is coming in and the last error the fetch saw
- The dashboard battery card shows one short line per sensor, with icons, and battery names are translated in every language. The admin battery tiles use the same icons and wrap long names (#131)
- Fix readings never being saved when File Path is a web address, such as the realtime.txt WeeWX writes on a Raspberry Pi. Test Connection said it worked
- Fix realtime.txt values the station does not have showing as 0, such as 0 °C indoors. Fix a UV index over 10 showing as a tenth of its value for Cumulus and WeeWX
- File Path now shows an example that fits each local data source instead of the Ecowitt file
- Water sections that are switched off no longer show a tab, and are left out of the sitemap
- The Ecowitt page says it also covers Fine Offset stations sold under other names
- German translation updates, thanks to @Trashwarez (#140)
- If you install by hand, run `php artisan migrate` after updating. Docker and the built-in updater do this for you

## [2026.10.0] - 2026-10-05

- WS90 and WS85 rain is now recorded from the piezo gauge. Auto picks the right gauge, and the Ecowitt page lets you choose one (#132)
- Ecowitt batteries now read the same on the admin and public dashboards for push, local file and cloud. The lightning sensor no longer shows Low when it is fine (#131)
- The Ecowitt cloud now stores every sensor: extra temperature and humidity channels, last lightning strike, air quality, CO2, soil, leaf and leak. The local file stores everything a push does
- New Ecowitt settings page: pick push, cloud or local file and see only what that needs. Find my stations fills in the MAC address, and a status line shows whether Ecowitt hears from your station. Every sensor channel can be named
- Gaps in your readings are filled from the Ecowitt cloud history every hour, for any source once cloud keys are set
- Newer sensors are stored and shown on a new More sensors card: WN38 black globe, WH52 soil EC, water level, wetness, water quality, WN34 probes and the WS90 wet state
- The community stations page no longer shows 0 stations when GitHub's limit runs out. A new site address replaces the old entry, switching sharing off removes it, and local addresses show as Local only

## [2026.09.8] - 2026-09-26

- Docker can now run everything in one container. Set `DOCKER_RUN_SCHEDULER=true` and the app container runs the scheduled tasks itself, so platforms that install one container per app, such as Unraid, work without a separate scheduler. It is off by default, so existing compose setups keep working unchanged
- Every scheduled task now runs at most once per slot, even if two schedulers are running
- Docker no longer needs an `APP_KEY` to start. If none is set, one is generated on first start and saved in the storage volume as `storage/app/.app-key`, so saved API keys and passwords survive a container recreate. A key you set yourself always wins
- Fix every page returning a 500 error when the storage volume is an empty host folder instead of a Docker volume
- Fix the WeatherLink settings page, which could not save a new station ID or v1 device ID, could not switch off demo mode or the other toggles, and put the saved API key and secret in the page source
- "Fetch Available Stations" on the WeatherLink page now lists the stations your API key can read and fills in the one you pick
- Fix the AEMET settings page replacing the API key with `********` when saved a second time. If AEMET stopped working for you, enter the key again (#97)
- WS90 battery and solar capacitor voltages now reach the dashboard on the local push and local file paths, not just the Ecowitt cloud API (#129)
- The highest rain rate record is now shown as a rate, such as 36.6 mm/h, instead of an amount (#130)
- WeatherNode is now licensed under AGPL-3.0

## [2026.09.7] - 2026-09-22

- Add station colour theming with WeatherNode, Ocean, Forest and Solar Flare palettes, each with light and dark modes while preserving the original WeatherNode Dark appearance for existing installations (#109)
- Let visitors choose light, dark or system colour mode, and let owners optionally offer selected preset or published custom themes; each visitor preference is stored separately in their browser (#109)
- Add the theme creator with isolated preview, colour validation, contrast guidance, and versioned JSON export and import (#109)
- Move public header controls into a compact Menu drawer and repair light-mode contrast across public, legal, authentication and error pages (#109)
- Generate Open Graph weather cards using the station's published theme so shared cards match the site (#109)
- Add animated METAR scenes, including Schiphol as the default, a visitor scene selector and an admin-configurable station default

## [2026.09.4] - 2026-09-09

- Fix DWD going quiet for a week after one failed lookup. If the nearest station could not be found once, the empty result was remembered for seven days and every later update returned without even trying. Nothing cleared it (#99)
- The forecast log now names the source it is polling. It used to say "forecast service", which told you nothing about what had failed
- A failed update no longer marks the old forecast as freshly fetched, so a source that has been failing for days is reported instead of looking healthy
- The "Offline" badge no longer appears over a forecast that is on the page and correct, and it warns when the forecast has stopped updating rather than only when it is missing

## [2026.09.3] - 2026-09-06

- Fix every forecast source except Yr.no going dark after a while. An API key that could not be read came back as null and crashed the forecast poller before it saved anything, which in Docker happens when APP_KEY is not kept across container recreations (#99)
- The poller no longer deletes the forecast it already has before fetching a new one. A single failed fetch used to empty it until the next success, while reporting that it had kept the old data
- Fix DWD returning its data in a shape the rest of the app discards, and saving it under a different cache key than the page reads. Both arrived with DWD in v2026.09.1
- The "Offline" badge follows the source you chose instead of always checking Yr.no, so it no longer reports a problem that is not there, or sends an alert titled "Forecast Data (Yr.no)"
- Fix Weather Underground reading the old v1 response format while calling the v3 API, which turned a good response into an empty forecast. Note that not every Weather Underground key can reach their hourly product, so the daily forecast now works on its own
- More German translation corrections

## [2026.09.2] - 2026-09-04

- DWD can now actually be selected. It shipped in v2026.09.1 as a working forecast service with no way to reach it: it was missing from the forecast source dropdown, so the only way to pick it was editing the database by hand (#81)
- New Settings > DWD page for the station id. Leave it empty and the nearest MOSMIX station to your coordinates is used
- AEMET finally has a link in the admin menu. Its settings page has existed since v2026.08.7 but was reachable only by typing the address
- Existing installs get the new dropdown entry from a migration, so run `php artisan migrate` after updating

## [2026.09.1] - 2026-09-04

- Add DWD as a forecast source. Deutscher Wetterdienst publishes MOSMIX, a forecast for each of its stations, as open data with no key or account needed. Switch DWD on in Admin > Settings > Open Data and it appears in the forecast source list; nothing changes over on its own (#81)
- With no station picked, the nearest one is found automatically. MOSMIX covers stations worldwide, not only German ones, so this is useful outside Germany too
- Corrections to 29 German strings, including "Ecowitt Datum Endpunkt" which meant date rather than data, and the air quality grade "Fair" which read as moderate instead of good

## [2026.09.0] - 2026-09-04

- Fix weather cards failing on Docker with a 500 and "undefined function imageftbbox()". The image was building GD with PNG only, losing FreeType, JPEG and WebP, because the build configured GD and then discarded that work before installing it (#87)
- The same fault made the proxied pressure charts fall back to PNG on Docker, so those now download at roughly a quarter of the size. The image build fails now if GD comes out missing any of the four (#74)
- Fix the PM2.5 widget showing "--" instead of the reading. A station with one sensor saw six empty rows, two of which were not sensors at all (#86)
- The radar widget's "+" button works on a fresh install. It was greyed out because the map opened at its own maximum zoom. Zooming in now sharpens the street map and scales the radar, which only has detail to zoom 7 (#59)
- Fix the satellite panel width on the radar page (#84)
- More German translations, and the missing Italian sea temperature strings

## [2026.08.9] - 2026-08-23

- Fix the header on a phone cutting off buttons when signed in as an admin. The row now wraps, and the header ends up shorter than it was (#78)
- The dashboard radar widget shows the most recent frame when the flat theme turns the animation off, instead of parking on one from two hours ago (#49)
- Fix expired file cache entries never being deleted from disk. On one install the sweep freed 27MB and took 45,477 files down to 768. The Docker entrypoint also stops running one chmod per file, which cost about two minutes on every container start (#43)
- History pages for days outside the recorded period now return 404. They used to answer for any date at all and link one day further back, so a crawler could walk from 2020 back to the year 1800 in each of the 18 languages. On one site that was 99% of all traffic (#55)
- robots.txt now blocks the API and the ?units= duplicates, asks Bing to slow down, and explains what every line does so you can adapt it
- Fix three Spanish translations: "Max temp" read as "maximum time" and "Min temp" read as "at what time?" (#79)

## [2026.08.8] - 2026-08-18

- Fix the Atlantic and Pacific pressure charts. NOAA retired both URLs, so they had been returning 404 and the page sat on "Loading" instead of saying so
- When a chart cannot be loaded the page now tries the rest of the list rather than giving up after one, and a failed 15 minute refresh keeps the chart already on screen
- Nine more regional charts: Canada, Alaska, Mexico, Hawaii, both US coasts, the Atlantic and Pacific tropics, and the whole northern hemisphere
- The chart picker is a dropdown rather than a row of buttons, which did not fit thirteen charts on a phone
- Region names are translated in all eighteen languages

## [2026.08.7] - 2026-08-18

- Fix radar tiles failing for everyone behind the tile proxy: RainViewer moved to hexadecimal frame ids and the path check only accepted digits (#35)
- The radar animation no longer strobes between frames, and the map no longer goes blank after switching provider
- The radar page honours the configured sources instead of a hardcoded list, and the admin can choose which sources appear on the radar card
- Fix the dashboard radar locking up after the first zoom (#52)
- Add AEMET support for stations in Spain (#22)
- Fix Ambient Weather credentials not being saved, and its current conditions going stale (#39, #61)
- Fix stale source detection: the freshness timestamps were read but never written, so no source was ever reported as stale (#48)
- Earthquakes are requested for the configured radius and period rather than the most recent worldwide events, which could return thirty quakes spanning an hour (#54)
- Marine data can use a coastal point instead of the station, so inland installs get waves, sea temperature and tides (#53)
- Add a Europe option to the pressure map, and serve the charts through the app instead of hotlinking them. The European chart drops from 4.4MB to roughly 0.4MB (#58)
- Stop shipping defaults that point at one particular install: the webcam URL, the station server URL and the NOAA application name (#42)
- Refuse destructive database commands in production, so an update can never drop an existing database
- Fill in the missing Italian translations, which covered roughly half the interface (#56)

## [2026.08.6] - 2026-08-17

- Fix individual sensor failures never being detected: the last-seen map was seeded with nulls and guarded with `isset()`, so no sensor was ever reported as failed and the alert could not fire at any threshold
- Sensor health alerts now go to the address set in Admin → Settings → Notifications. They previously needed an `alerts.email` key that had no admin field and no seeder row, so unless you had added it by hand nothing was ever sent
- Sensors are detected from the normalized reading columns rather than only Ecowitt battery keys, so outdoor temp/humidity, wind, rain, solar and UV are covered for every data source. A station that keeps sending indoor values while its outdoor array is silent no longer looks healthy
- An alert that could not be delivered is no longer recorded as sent. A failure detected before notifications were configured used to silence the alert for 24 hours after they were, and a second sensor failing produced nothing
- The admin dashboard lists every known sensor with its state and last-seen time instead of dropping the missing ones, which is what made a failed sensor look like it had never existed
- Alert threshold is configurable and now defaults to 30 minutes instead of 120; existing installs still on the old default are moved to 30
- Sensor health no longer rescans the reading window on every admin page load, which added seconds on stations recording every minute
- Alert webhooks verify TLS certificates. One pointed at a self-signed host will now fail, with the reason in the log

## [2026.08.5] - 2026-08-10

- Add API documentation covering the public endpoints, authentication and integration examples (`docs/API.md`, linked from the README)
- Show ready-to-copy curl examples on the admin API keys page
- Allowlist those examples in the secret scan; their `X-API-Key: YOUR_API_KEY` placeholder tripped a false positive

## [2026.08.4] - 2026-08-09

- Fix Docker containers on MySQL or Postgres stalling at startup with an empty log: the entrypoint derived a SQLite path from `DB_DATABASE`, which is a schema name on those drivers, and ended up recursively chowning the whole application directory (#34)
- Radar tiles are no longer written into the cache store. On MySQL the cache table cannot hold PNG bytes, so tiles were either served as a blank pixel and then 500, or silently truncated and re-fetched every time (#37)
- Docker now uses a file-backed cache instead of the database, and the entrypoint re-checks ownership after its own bootstrap commands, which is what made a file cache fail before
- The php-fpm pool is sized from the container's memory limit rather than the stock 5 workers, so a dashboard load no longer queues behind its own radar tiles. `PHP_FPM_MAX_CHILDREN` overrides it
- Fix the published `weathernode-deploy.zip.sha256` not matching the zip, which made `shasum -c` fail on a perfectly good download. In-app updates were unaffected, they use GitHub's own asset digest
- Fix the update check being scheduled twice when `updater.notify_email` was enabled, which sent admins two emails a day

## [2026.08.3] - 2026-08-09

- Visitor analytics now reads the daily rollup instead of rebuilding every chart from raw logs on each request, which took roughly 700ms on a busy site and grew with traffic
- The rollup stores bot-excluded figures too, so the default view can use it; historical days are filled in automatically on the first nightly run after upgrading
- Days the scheduler previously missed are now picked up rather than being lost when the raw logs age out
- Fix `visitorlog:rollup --date=` failing when that day already had a row
- The range selector says how much data actually exists, and gains another year for each year the install has been running
- New weekly job returns space freed by the nightly purges to the filesystem; SQLite never shrank the file on its own, and a real install was 64% empty space
- Note: the visitor page reads the rollup, so figures fill in after the first nightly run (or run `php artisan visitorlog:rollup` to do it now)

## [2026.08.2] - 2026-08-09

- Quick Stats bar tiles can now be toggled in Settings → Dashboard Widgets and reordered on the dashboard in edit mode (#13)
- Fix Docker upgrades silently skipping database migrations: migrations now run from a copy inside the image that no volume can cover; the data volume moves to `/var/lib/weathernode` (optional cleanup, existing compose files keep working — see DOCKER.md)
- Fix the in-app updater deleting a release's migrations on SQLite installs, so `migrate` ran against an empty folder and reported success
- Show a banner in the admin area when a new release is available (checked daily, can be turned off on the Updates page)
- Stop browser-caching the dashboard for admins so settings changes show up without a hard refresh
- Note: migrations skipped by either bug are applied on the first start after this update — take a backup before upgrading

## [2026.08.01] - 2026-08-07

- Fix webcam image refresh after the dashboard renders conditional widgets
- Refresh webcam snapshots in both image-only and image-with-stream modes
- Show a compact, mobile-friendly image update time and failure status
- Only show data saver controls for paused livestreams

## [2026.07.2] - 2026-07-31

- Localize weekly temperature chart day labels to the active site locale
- Return English i18n keys from WeatherReading accessors (compass, Beaufort, UV, PM2.5)
- Localize wind rose and history/day chart compass labels
- Neutralize hardcoded MeteoUitgeest branding defaults to WeatherNode
- Map realtime.txt average wind direction and daily max gust fields
- Unify missing jsLocale fallback to en-US

## [2026.07.1] - 2026-07-30

- Footer "Data since" year now uses `station.start_date` instead of a hardcoded 2020
- Statistics "Most sunshine hours" is populated from Cumulus/WD sunshine data (with radiation estimate fallback)
- Weather alerts widget shows up to 3 alerts with severity colors
- Fixed Docker multi-arch image `manifest unknown` pull errors

## [2027.01.1] - 2027-01-02

### Added

- **In-page weather alert toasts** — non-intrusive slide-down notifications at the top-center of the dashboard for extreme conditions
  - Reuses existing `AlertAggregatorService` backend alerts (severity ≥ 3: lightning, UV, AQI, pollen, waves, fire, floods, frost)
  - Real-time frontend checks reusing existing FX condition booleans: heavy rain (≥ 10 mm/h), storm-force wind gusts (≥ 89 km/h), extreme heat (≥ 35 °C), extreme cold (≤ −10 °C), slippery roads (isSnowing)
  - Max 2 visible toasts; 12-second auto-dismiss; coloured left accent strip; manual dismiss button
  - All visual weather effects (rain drops, snow particles, wind, fog, lightning flash) remain completely independent and untouched
- **Frost warning** — `checkFrost()` added to `LocalWarningService`: scans the first 24 hourly forecast entries; severity 3 (orange) if min ≤ −2 °C, severity 2 (yellow) if ≤ 2 °C; `warning_type = 'frost'`
- **Pollen / Allergy Forecast** — new `/pollen` tab on `/air-quality`; dashboard widget links through
  - Data sources blended by priority: Ambee (paid, optional) → Google Pollen API (optional) → Open-Meteo Air Quality (free default)
  - Shows today's overall risk index, per-category risk badges (grass / tree / weed), grains/m³ counts, 5-day forecast bar chart, species breakdown table, colour-coded allergy advice cards
  - Polled hourly via `weather:poll-external --source=pollen`; admin settings at `/admin/settings/pollen`
- **Water page** — dedicated `/water` section replacing the old Sky & Sea tides tab, with four sub-routes served independently for fast loading:
  - **Tides** (`/water`) — Rijkswaterstaat Waterinfo API; tidal curve (12 h past + 48 h future), 3-day tide table, trend arrow, NAP reference; admin settings at `/admin/settings/tide`
  - **Waves** (`/water/waves`) — Open-Meteo Marine API; wave height/period/direction, wind wave vs. swell separation; admin settings at `/admin/settings/waves`
  - **Sea Temperature** (`/water/temp`) — sea surface temperature from Open-Meteo Marine with trend chart
  - **Rivers** (`/water/rivers`) — multi-provider river level data; Rijkswaterstaat (329+ stations via live catalog); provider registry pattern for future sources; admin settings at `/admin/settings/rivers`
- **Social Sharing Cards** — dynamic 1200×630 Open Graph PNG images served at `/og/*.png`
  - 9 card types: Home (live), Forecast, History, Statistics, Fire Weather, Air Quality, Astronomy, Aviation, Generic
  - Powered by `intervention/image` v3 with GD or Imagick driver (auto-detected, admin-selectable)
  - Station logo composited onto every card; dark branded design with per-page accent colours
  - PNGs are base64-encoded before caching so any cache driver (file, database, Redis) handles them safely
  - Admin settings page at `/admin/settings/og` with driver status badges and live preview links
  - All 14 public page views emit a dynamic `og:image` meta tag when OG is enabled
- **Share & Embed page** (`/share`) — public page accessible from the fat footer "Share & Embed" link
  - Large social share buttons for WhatsApp, X/Twitter, Facebook, Telegram, and copy-link
  - Per-page compact share buttons for Live, Forecast, Fire Weather, Statistics, Air Quality, Astronomy
  - Grid of OG card embed previews with `<img>` snippet + "Copy code" button when OG is enabled
- **Phenology / Season Tracker** — new section on `/statistics` (year-aware)
  - Day-type count grid (6 KNMI types): Frost, Ice, Spring, Summer, Tropical, Precipitation days
  - Seasonal milestones table: first/last occurrences vs. historical average date with ± days
  - GDD accumulation area chart (ApexCharts, base 10 °C, from Jan 1)
  - Powered by `PhenologyCalculator` service; cached per year, warmed daily at 00:10
- **Fire Weather page** (`/fire-weather`)
  - Angström Index with colour-coded danger badge (Low / Moderate / High / Extreme)
  - Consecutive dry days counter, 7-day and 30-day rolling rain totals
  - 90-day historical chart with ApexCharts, colour-coded markers, threshold annotation lines
  - Powered by `FireWeatherCalculator` service; cached until 00:10 next day
- **Statistics: climate comparison** — compare two date ranges side by side (JSON endpoint + tab UI)
- **Astronomy, Aviation, Forecast, Pressure pages** — added meta descriptions, scientific intro text, and localized content across 18 languages

### Changed

- `daily-cache-warm` scheduler (00:10 daily) extended to also rebuild OG image caches for fire weather and statistics year cards
- Home OG card cache TTL reduced from 30 minutes to 5 minutes (station updates every ~1 minute)
- Admin sidebar "Display" section now includes a "Social Sharing Cards" link

### Fixed

- Docker first-boot reliability improvements:
  - startup now normalizes writable permissions for mounted `storage/`, `bootstrap/cache`, and `database` paths to avoid readonly SQLite and log-file permission failures on stricter hosts
  - auth redirect URL generation now consistently honors configured `APP_URL` (including custom host ports such as `:8089`)
- Documentation updates for Docker/Unraid troubleshooting:
  - valid Laravel `APP_KEY` format (`base64:` + 32-byte key)
  - custom-port `APP_URL` examples and redirect verification
  - first-boot diagnostics workflow for isolating scheduler noise vs web request failures

- PHP 8.4 `ErrorException: Undefined array key` on `/admin/settings/og` when `og.*` settings had not yet been seeded — fixed by using `Collection::get()` instead of array access `[]`
- OG image endpoints returning a cascading `JsonException: Malformed UTF-8 characters` error (caused by binary PNG data appearing in Ignition's exception context) — fixed by wrapping all generation in `try/catch` with clean logging and base64-encoding cached values

---

## Notes

- See `temp/feature-roadmap.md` for upcoming features
- See `docs/` for legal, terms, and privacy documentation
