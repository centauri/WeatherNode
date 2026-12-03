<?php

namespace App\Services\OpenData;

class DwdProvider extends BaseProvider
{
    public function getName(): string
    {
        return 'DWD';
    }

    public function getCountry(): string
    {
        return 'DE';
    }

    public function getDescription(): string
    {
        return 'Deutscher Wetterdienst - Open data for 2-hour 1x1 km radar nowcast (RV), weather forecasts, warnings, pollen forecasts, and climate data covering Germany and Central Europe.';
    }

    public function getFeatures(): array
    {
        return ['radar', 'radar_nowcast', 'forecast', 'warnings', 'pollen', 'climate'];
    }

    public function getSettingsKey(): string
    {
        return 'dwd';
    }

    public function isImplemented(): bool
    {
        return true;
    }

    public function getApiUrl(): ?string
    {
        return 'https://www.dwd.de/EN/ourservices/opendata/opendata.html';
    }

    public function getCoverageArea(): string
    {
        return 'Germany & Central Europe';
    }
}
