<?php

namespace App\Services\Alerts;

use App\Models\Setting;

class AlertServiceFactory
{
    /**
     * Get the appropriate alert service based on configuration
     */
    public static function make(): AlertServiceInterface
    {
        $source = Setting::getValue('alerts.source', 'europe');
        
        return match($source) {
            'europe' => app(MeteoalarmService::class),
            'dwd' => app(DwdAlertService::class),
            'usa' => app(NWSAlertService::class),
            'canada' => app(CanadaAlertService::class),
            'uk' => app(UKMetOfficeService::class),
            'australia' => app(AustraliaAlertService::class),
            default => app(MeteoalarmService::class),
        };
    }

    /**
     * Human-readable badge label for an alert source key.
     */
    public static function sourceLabel(?string $source = null): string
    {
        $key = $source ?? (string) Setting::getValue('alerts.source', 'europe');

        return match ($key) {
            'dwd' => 'DWD',
            'usa' => 'NWS',
            'canada' => 'Environment Canada',
            'uk' => 'Met Office',
            'australia' => 'BOM',
            default => 'Meteoalarm',
        };
    }

    /**
     * Human-readable label for the configured alert region across sources.
     */
    public static function configuredRegionLabel(): string
    {
        $source = (string) Setting::getValue('alerts.source', 'europe');

        if ($source === 'dwd') {
            return DwdAlertService::configuredRegionLabel();
        }

        if ($source === 'europe') {
            $customName = trim((string) Setting::getValue('alerts.region_name', ''));
            if ($customName !== '') {
                return $customName;
            }

            $regionCode = (string) Setting::getValue('alerts.region_code', '');

            return config('meteoalarm_regions.regions')[$regionCode] ?? $regionCode;
        }

        return match ($source) {
            'usa' => trim((string) Setting::getValue('alerts.us_zone', '')) ?: strtoupper((string) Setting::getValue('alerts.us_state', '')),
            'canada' => trim((string) Setting::getValue('alerts.ca_region_code', '')) ?: strtoupper((string) Setting::getValue('alerts.province', '')),
            'uk' => self::getUKRegions()[strtolower((string) Setting::getValue('alerts.uk_region', ''))] ?? (string) Setting::getValue('alerts.uk_region', ''),
            'australia' => self::getAustralianStates()[strtolower((string) Setting::getValue('alerts.au_state', ''))] ?? (string) Setting::getValue('alerts.au_state', ''),
            default => '',
        };
    }

    /**
     * Get available alert sources
     */
    public static function getSources(): array
    {
        return [
            'europe' => [
                'name' => 'Meteoalarm (Europe)',
                'description' => '35 European countries',
                'regions' => self::getEuropeanCountries(),
            ],
            'dwd' => [
                'name' => 'DWD (Germany)',
                'description' => 'Deutscher Wetterdienst (no API key)',
                'regions' => DwdAlertService::STATES,
            ],
            'usa' => [
                'name' => 'NWS (USA)',
                'description' => 'National Weather Service',
                'regions' => self::getUSStates(),
            ],
            'canada' => [
                'name' => 'Environment Canada',
                'description' => 'Canadian weather alerts',
                'regions' => self::getCanadianProvinces(),
            ],
            'uk' => [
                'name' => 'Met Office (UK)',
                'description' => 'UK weather warnings',
                'regions' => self::getUKRegions(),
            ],
            'australia' => [
                'name' => 'BOM (Australia)',
                'description' => 'Bureau of Meteorology',
                'regions' => self::getAustralianStates(),
            ],
        ];
    }

    private static function getEuropeanCountries(): array
    {
        return [
            'AT' => 'Austria', 'BA' => 'Bosnia-Herzegovina', 'BE' => 'Belgium', 
            'BG' => 'Bulgaria', 'CH' => 'Switzerland', 'CY' => 'Cyprus', 
            'CZ' => 'Czechia', 'DE' => 'Germany', 'DK' => 'Denmark', 
            'EE' => 'Estonia', 'ES' => 'Spain', 'FI' => 'Finland', 
            'FR' => 'France', 'GR' => 'Greece', 'HR' => 'Croatia', 
            'HU' => 'Hungary', 'IE' => 'Ireland', 'IS' => 'Iceland', 
            'IT' => 'Italy', 'LT' => 'Lithuania', 'LU' => 'Luxembourg', 
            'LV' => 'Latvia', 'MD' => 'Moldova', 'ME' => 'Montenegro', 
            'MK' => 'North Macedonia', 'MT' => 'Malta', 'NL' => 'Netherlands', 
            'NO' => 'Norway', 'PL' => 'Poland', 'PT' => 'Portugal', 
            'RO' => 'Romania', 'RS' => 'Serbia', 'SE' => 'Sweden', 
            'SI' => 'Slovenia', 'SK' => 'Slovakia', 'UK' => 'United Kingdom',
        ];
    }

    private static function getUSStates(): array
    {
        return [
            'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 
            'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado',
            'CT' => 'Connecticut', 'DE' => 'Delaware', 'FL' => 'Florida',
            'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho',
            'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa',
            'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana',
            'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts',
            'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi',
            'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska',
            'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey',
            'NM' => 'New Mexico', 'NY' => 'New York', 'NC' => 'North Carolina',
            'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma',
            'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
            'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee',
            'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont',
            'VA' => 'Virginia', 'WA' => 'Washington', 'WV' => 'West Virginia',
            'WI' => 'Wisconsin', 'WY' => 'Wyoming',
        ];
    }

    private static function getCanadianProvinces(): array
    {
        return [
            'AB' => 'Alberta', 'BC' => 'British Columbia', 'MB' => 'Manitoba',
            'NB' => 'New Brunswick', 'NL' => 'Newfoundland and Labrador',
            'NS' => 'Nova Scotia', 'NT' => 'Northwest Territories',
            'NU' => 'Nunavut', 'ON' => 'Ontario', 'PE' => 'Prince Edward Island',
            'QC' => 'Quebec', 'SK' => 'Saskatchewan', 'YT' => 'Yukon',
        ];
    }

    /**
     * The regions in the Met Office warning feed, with the names the feed
     * itself uses. Any other code gives a 404.
     *
     * @see https://weather.metoffice.gov.uk/guides/rss
     */
    private static function getUKRegions(): array
    {
        return [
            'uk' => 'UK Overview',
            'ta' => 'Central, Tayside & Fife',
            'dg' => 'Dumfries, Galloway, Lothian & Borders',
            'em' => 'East Midlands',
            'ee' => 'East of England',
            'gr' => 'Grampian',
            'he' => 'Highlands & Eilean Siar',
            'se' => 'London & South East England',
            'ne' => 'North East England',
            'nw' => 'North West England',
            'ni' => 'Northern Ireland',
            'os' => 'Orkney & Shetland',
            'sw' => 'South West England',
            'st' => 'Strathclyde',
            'wl' => 'Wales',
            'wm' => 'West Midlands',
            'yh' => 'Yorkshire & Humber',
        ];
    }

    private static function getAustralianStates(): array
    {
        return [
            'nsw' => 'New South Wales',
            'vic' => 'Victoria',
            'qld' => 'Queensland',
            'wa' => 'Western Australia',
            'sa' => 'South Australia',
            'tas' => 'Tasmania',
            'nt' => 'Northern Territory',
            'act' => 'Australian Capital Territory',
        ];
    }
}
