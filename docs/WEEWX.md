# Connect more stations with WeeWX

Is your weather station not on the WeatherNode list? WeeWX can probably connect it.

[WeeWX](https://weewx.com) is free software that runs on a small computer next to your station, often a Raspberry Pi. It reads your station over USB, serial or radio. It works with more than 70 station models from brands like AcuRite, Davis, Fine Offset, LaCrosse, Oregon Scientific, Peet Bros, RainWise, Hideki and Vaisala. See the [full list](https://weewx.com/hardware.html).

There are two ways to get WeeWX readings into WeatherNode:

- **Upload (easiest).** WeeWX sends its readings to WeatherNode. You don't need to install anything extra, and it works wherever WeatherNode runs, as long as the WeeWX computer can reach it. WeatherNode saves a reading about once a minute.
- **File.** WeeWX writes a small file called `realtime.txt`, and WeatherNode reads it every minute. Use this if WeatherNode can reach the WeeWX computer but not the other way round.

## Step 1: Install WeeWX

Follow the quick start for your system in the [WeeWX docs](https://weewx.com/docs). Make sure WeeWX shows readings from your station before you go on.

You will edit `weewx.conf` in the next steps. You can find it here:

- Installed with `apt`: `/etc/weewx/weewx.conf`
- Installed with `pip`: `~/weewx-data/weewx.conf`

## Way 1: Upload

WeeWX can upload to Weather Underground. You point that upload at WeatherNode instead.

1. In the WeatherNode admin panel, go to **Live Data Source**.
2. Set **Primary Live Data Source** to **Wunderground upload (push)** and click **Save Changes**. WeatherNode makes a station key and shows the upload address, the key and the settings for WeeWX.
3. In `weewx.conf`, find the `[[Wunderground]]` part under `[StdRESTful]`. Change it to the settings WeatherNode shows. They look like this:

   ```ini
   [StdRESTful]
       [[Wunderground]]
           enable = true
           station = weathernode
           password = <your station key>
           rapidfire = true
           server_url = https://<your WeatherNode>/api/wu/receive
   ```

4. Restart WeeWX:

   ```sh
   sudo systemctl restart weewx
   ```

5. Back on the **Live Data Source** page, **Last upload** should now show a time. **Test Connection** checks the same thing.

![Live Data Source page with Wunderground upload picked, showing the upload address, station key and WeeWX settings](../screenshots/admin-livedata-wupush.webp)

Good to know:

- WeeWX has only one Weather Underground upload, so this replaces uploads to the real Weather Underground.
- With `rapidfire = true`, WeeWX sends every few seconds. WeatherNode answers them all and saves one reading a minute. Without it, WeeWX sends once every archive period, which is 5 minutes by default.
- If a station key gets out, tick **Make a new station key when I save** and put the new key in `weewx.conf`.

**Other devices.** Meteobridge and many consoles can also upload to a Wunderground-style address. Use the upload address from WeatherNode as the server, anything as the station ID, and the station key as the password or key.

## Way 2: File

### Install the crt extension

Run this on the computer that runs WeeWX:

```sh
weectl extension install https://github.com/matthewwall/weewx-crt/archive/master.zip
```

If you installed WeeWX with `apt`, put `sudo` in front.

crt needs `distutils`, which Python 3.12 and newer no longer include. If WeeWX stops with `No module named 'distutils'`, install setuptools, which brings it back:

- Installed with `apt`: `sudo apt install python3-setuptools`
- Installed with `pip`: run `pip install setuptools` in the same Python environment as WeeWX

### Choose where the file goes

Look for the `[CumulusRealTime]` section in `weewx.conf`. Pick the option that fits your setup.

**A. WeatherNode runs on the same computer.** Keep the default:

```ini
[CumulusRealTime]
    filename = /var/tmp/realtime.txt
```

In WeatherNode, the file path is `/var/tmp/realtime.txt`.

**B. WeatherNode runs on another computer in your home.** Write the file into the WeeWX web folder:

```ini
[CumulusRealTime]
    filename = /var/www/html/weewx/realtime.txt
```

The computer running WeeWX needs a web server for this, such as nginx (`sudo apt install nginx`). See [WeeWX web server setup](https://weewx.com/docs/5.2/usersguide/webserver/).

In WeatherNode, the file path is `http://<your-pi>/weewx/realtime.txt`. Replace `<your-pi>` with the name or IP address of the computer running WeeWX, for example `http://raspberrypi.local/weewx/realtime.txt`.

**C. WeatherNode runs online.** Use Way 1 instead. It is simpler and updates every minute.

Restart WeeWX (`sudo systemctl restart weewx`). Open the file, or the web address in your browser. You should see one line of numbers that changes every few seconds.

### Set up WeatherNode

1. In the admin panel, go to **Live Data Source**.
2. Set **Primary Live Data Source** to **WeeWX**.
3. Set **Fetch Mode** to **Local file**.
4. Fill in **File Path** with the path or web address from above.
5. Click **Save Changes**.
6. Click **Test Connection**. It tests the saved settings, so save first.

![Live Data Source page with WeeWX picked and a web address as the file path](../screenshots/admin-livedata-weewx.webp)

You don't need to set any units. WeatherNode reads the units from the file and converts them for you.

## Additional Sensor Feeds (alongside another primary station)

Use this when WeatherNode already gets its data from another station, for example Ecowitt Local, and you only want some WeeWX sensors as extras. Keep your primary live data source as it is and add WeeWX under **Settings → Additional Sensor Feeds**. WeatherNode never overwrites a value your primary station already has.

The Wunderground upload and `realtime.txt` only carry the main outdoor and indoor readings. To get extra channels such as `extraTemp1` or `extraHumid1`, let WeeWX write a small JSON file.

### Step 1: make WeeWX write a JSON file

Save this as `weathernode.json.tmpl` in your skin folder. For the Seasons skin that is `/etc/weewx/skins/Seasons/` if you installed with `apt`, or `~/weewx-data/skins/Seasons/` if you installed with `pip`.

```
{
  "units": "metric",
  "dateTime": $current.dateTime.raw,
  "extraTemp1": $current.extraTemp1.degree_C.format(add_label=False, localize=False, None_string="null"),
  "extraHumid1": $current.extraHumid1.format(add_label=False, localize=False, None_string="null"),
  "extraTemp2": $current.extraTemp2.degree_C.format(add_label=False, localize=False, None_string="null"),
  "extraHumid2": $current.extraHumid2.format(add_label=False, localize=False, None_string="null")
}
```

Only list sensors your station really has. Each part of a line does a job:

- `dateTime` tells WeatherNode when the values were measured. Keep this line. Without it, WeatherNode may not notice that WeeWX has stopped.
- `.degree_C` sends temperatures in Celsius, even when your WeeWX reports use Fahrenheit. That matches `"units": "metric"`.
- `add_label=False` leaves out the unit text, so the file is valid JSON.
- `localize=False` always uses a dot as the decimal sign, even if your computer is set to a language that uses a comma.
- `None_string="null"` writes `null` when a sensor has no value, instead of `N/A`, which would break the file.

Then open `skin.conf` in the same folder. Find `[CheetahGenerator]` and, inside it, `[[ToDate]]`. Add these lines there:

```ini
        [[[weathernode]]]
            template = weathernode.json.tmpl
```

Restart WeeWX (`sudo systemctl restart weewx`). After the next archive period (usually 5 minutes), `weathernode.json` shows up in the WeeWX web folder next to `index.html`. Open it in your browser to check it.

### Step 2: add the feed in WeatherNode

Pick the option that fits your setup.

**A. WeatherNode can reach the WeeWX computer** (same computer or same home network). WeatherNode fetches the file itself.

1. Go to **Settings → Additional Sensor Feeds**.
2. Under **Add feed**, pick **JSON pull (URL)** and give it a name.
3. Fill in **JSON URL**, for example `http://raspberrypi.local/weewx/weathernode.json`.
4. Click **Save feed**.

**B. WeatherNode runs online.** WeeWX sends the file to WeatherNode.

1. Go to **Settings → Additional Sensor Feeds**.
2. Under **Add feed**, pick **JSON push (webhook)** and give it a name.
3. Copy the **Push URL**. It ends with the feed's secret token.
4. On the WeeWX computer, run `crontab -e` and add this line. Use your own Push URL and the path to your WeeWX web folder:

   ```sh
   */5 * * * * curl -fsS -X POST -H "Content-Type: application/json" --data @/var/www/html/weewx/weathernode.json https://weather.example.com/api/sensors/push/YOUR_FEED_TOKEN
   ```

### Step 3: choose where each sensor goes

1. Open the feed and click **Discover sensors**. A pull feed is read right away. A push feed needs one upload first.
2. For each sensor, pick where it goes: a free extra channel with its own label, an empty main station slot, or the **More Sensors** card.
3. Click **Save feed**.
4. Go to **Dashboard Widgets** and turn on **Extra Temperatures** (the extra channels) or **More Sensors**. Both cards are off by default.

The file updates once every archive period. Set **Stale after (minutes)** to about three times that period, so 15 for the usual 5 minutes. When WeeWX stops, the file keeps its last `dateTime`. WeatherNode sees that the values are too old and stops adding them after that time.

The history page of a day draws the temperature channels as Temperature 1 to 8. It does not show your labels or the extra humidity channels.

### Only need the main outdoor readings?

If you only want WeeWX's main outdoor or indoor values, you can skip the template. Add a feed of type **Wunderground upload (push)** and set up `weewx.conf` as in step 3 of Way 1. Use the station key this feed shows, and keep your primary live data source as it is.

## If something is wrong

**Upload: Last upload stays empty.** Check the WeeWX log. `ERROR: wrong station key` means the password in `weewx.conf` doesn't match the key in WeatherNode. If there are connection errors, open the upload address in a browser on the WeeWX computer.

**File: many values are missing.** Some station drivers send only part of the readings each time. Add `binding = archive` to `[CumulusRealTime]` and restart WeeWX. The file then updates once every archive period instead of every few seconds.

**File: average wind, gust or wind direction is missing.** WeeWX needs an archive period of 5 minutes or less to work these out. In `[StdArchive]`, set `archive_interval = 300`.

**File: there is no file.** The user that runs WeeWX must be allowed to write to the folder. Check the WeeWX log for errors from `crt`.

**File: Test Connection fails with a web address.** Open the address in a browser on the computer that runs WeatherNode. If it doesn't load there, WeatherNode can't load it either.
