<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class EnergyDataProvider
{
    private const INSTALLED_KWC = 30.0;
    private const BATTERY_CAPACITY_KWH = 10.0;
    private const HTTP_TIMEOUT_SECONDS = 4.0;
    private const HTTP_MAX_DURATION_SECONDS = 5.0;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getDashboardData(float $lat, float $lon, string $place): array
    {
        $todayPrices = $this->fetchFrenchSpotPricesToday();
        $priceHistory = $this->fetchFrenchPriceHistory();
        $grid = $this->fetchFrenchGridData();
        $weather = $this->fetchWeatherData($lat, $lon);
        $arbitrage = $this->buildArbitragePlan($todayPrices['labels'], $todayPrices['values'], $weather['radiation24']);
        $tomorrowForecast = $this->buildTomorrowForecast($todayPrices, $weather);

        $estimatedPvToday = $this->estimatePvToday($weather['todayRadiationWhM2']);

        return [
            'site' => [
                'name' => $place,
                'installedKwc' => self::INSTALLED_KWC,
                'batteryCapacityKwh' => self::BATTERY_CAPACITY_KWH,
            ],
            'location' => [
                'label' => $place,
                'lat' => round($lat, 4),
                'lon' => round($lon, 4),
            ],
            'kpi' => [
                'avgTodayPriceEurKwh' => $todayPrices['avgPriceEurKwh'],
                'currentPriceEurKwh' => $todayPrices['currentPriceEurKwh'],
                'bestBuyHour' => $todayPrices['bestBuyHour'],
                'bestSellHour' => $todayPrices['bestSellHour'],
                'nationalConsumptionMw' => $grid['currentConsumptionMw'],
                'ecowattColor' => $grid['ecowattColorLabel'],
                'localTempC' => $weather['currentTemperatureC'],
                'estimatedPvTodayKwh' => $estimatedPvToday,
                'arbitrageNetEur' => $arbitrage['estimatedNetEur'],
                'predictedImportTomorrowKwh' => $tomorrowForecast['strategy']['projectedImportKwh'],
                'predictedMarginTomorrowEur' => $tomorrowForecast['strategy']['projectedBalanceEur'],
            ],
            'series' => [
                'todayPrice' => [
                    'labels' => $todayPrices['labels'],
                    'values' => $todayPrices['values'],
                    'buyKwh' => $arbitrage['buySeriesKwh'],
                    'sellKwh' => $arbitrage['sellSeriesKwh'],
                ],
                'priceHistory' => [
                    'labels' => $priceHistory['labels'],
                    'values' => $priceHistory['values'],
                ],
                'nationalConsumption' => [
                    'labels' => $grid['historyLabels'],
                    'values' => $grid['historyValues'],
                ],
                'weather48h' => [
                    'labels' => $weather['labels48h'],
                    'temperature' => $weather['temp48h'],
                    'cloud' => $weather['cloud48h'],
                ],
                'tomorrowStrategy' => [
                    'labels' => $tomorrowForecast['labels'],
                    'prices' => $tomorrowForecast['priceForecastEurKwh'],
                    'load' => $tomorrowForecast['loadForecastKwh'],
                    'pv' => $tomorrowForecast['pvForecastKwh'],
                    'import' => $tomorrowForecast['strategy']['importSeriesKwh'],
                    'buy' => $tomorrowForecast['strategy']['buySeriesKwh'],
                    'sell' => $tomorrowForecast['strategy']['sellSeriesKwh'],
                ],
            ],
            'arbitrage' => $arbitrage,
            'forecast' => $tomorrowForecast,
            'apiStatus' => [
                'price' => $todayPrices['source'],
                'grid' => $grid['source'],
                'weather' => $weather['source'],
                'forecast' => $tomorrowForecast['source'],
                'forecastAi' => $tomorrowForecast['ai']['source'],
            ],
            'notifications' => [
                [
                    'level' => 'info',
                    'message' => sprintf('Signal Ecowatt: %s - %s', $grid['ecowattColorLabel'], $grid['ecowattMessage']),
                ],
                [
                    'level' => 'info',
                    'message' => 'Production locale affichee en estimation meteo faute de telemetrie onduleur client.',
                ],
                [
                    'level' => 'success',
                    'message' => sprintf('Arbitrage auto: achat %.1f kWh, vente %.1f kWh, gain estime %.2f EUR/jour.', $arbitrage['estimatedBuyKwh'], $arbitrage['estimatedSellKwh'], $arbitrage['estimatedNetEur']),
                ],
                [
                    'level' => 'info',
                    'message' => sprintf('Prevision J+1: import %.1f kWh, export %.1f kWh, marge projetee %.2f EUR.', $tomorrowForecast['strategy']['projectedImportKwh'], $tomorrowForecast['strategy']['projectedExportKwh'], $tomorrowForecast['strategy']['projectedBalanceEur']),
                ],
            ],
        ];
    }

    /**
     * @return array{labels: list<string>, values: list<float>, avgPriceEurKwh: float, currentPriceEurKwh: float, bestBuyHour: string, bestSellHour: string, source: string}
     */
    private function fetchFrenchSpotPricesToday(): array
    {
        try {
            $tz = new \DateTimeZone('Europe/Paris');
            $today = new \DateTimeImmutable('today', $tz);
            $now = new \DateTimeImmutable('now', $tz);

            $data = $this->requestJson('https://api.energy-charts.info/price', [
                'bzn' => 'FR',
                'start' => $today->format('Y-m-d'),
            ]);
            $timestamps = $data['unix_seconds'] ?? [];
            $prices = $data['price'] ?? [];
            if (!is_array($timestamps) || !is_array($prices)) {
                throw new \RuntimeException('Invalid price payload');
            }

            $hourly = [];
            foreach ($timestamps as $i => $ts) {
                if (!isset($prices[$i])) {
                    continue;
                }

                $dt = (new \DateTimeImmutable('@' . (int) $ts))->setTimezone($tz);
                if ($dt->format('Y-m-d') !== $today->format('Y-m-d')) {
                    continue;
                }

                $label = $dt->format('H:00');
                if (!isset($hourly[$label])) {
                    $hourly[$label] = ['sum' => 0.0, 'count' => 0];
                }

                $hourly[$label]['sum'] += (float) $prices[$i] / 1000;
                ++$hourly[$label]['count'];
            }

            $labels = [];
            $values = [];
            for ($h = 0; $h < 24; ++$h) {
                $label = sprintf('%02d:00', $h);
                if (!isset($hourly[$label])) {
                    continue;
                }
                $labels[] = $label;
                $values[] = round($hourly[$label]['sum'] / $hourly[$label]['count'], 3);
            }

            if (count($labels) >= 24) {
                $currentHour = $now->format('H:00');
                $currentIndex = array_search($currentHour, $labels, true);
                $current = is_int($currentIndex) ? $values[$currentIndex] : (float) end($values);

                return [
                    'labels' => $labels,
                    'values' => $values,
                    'avgPriceEurKwh' => round($this->average($values), 3),
                    'currentPriceEurKwh' => round($current, 3),
                    'bestBuyHour' => $this->bestHour($labels, $values, false),
                    'bestSellHour' => $this->bestHour($labels, $values, true),
                    'source' => 'API FR prix (Energy-Charts)',
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Price today API failed', ['error' => $e->getMessage()]);
        }

        $labels = [];
        $values = [];
        for ($h = 0; $h < 24; ++$h) {
            $labels[] = sprintf('%02d:00', $h);
            $values[] = round(0.12 + 0.04 * sin(($h - 7) / 24 * 2 * M_PI), 3);
        }

        return [
            'labels' => $labels,
            'values' => $values,
            'avgPriceEurKwh' => round($this->average($values), 3),
            'currentPriceEurKwh' => $values[(int) date('G')] ?? $values[12],
            'bestBuyHour' => $this->bestHour($labels, $values, false),
            'bestSellHour' => $this->bestHour($labels, $values, true),
            'source' => 'Fallback prix FR',
        ];
    }

    /**
     * @return array{labels: list<string>, values: list<float>}
     */
    private function fetchFrenchPriceHistory(): array
    {
        try {
            $tz = new \DateTimeZone('Europe/Paris');
            $start = (new \DateTimeImmutable('-13 days', $tz))->format('Y-m-d');

            $data = $this->requestJson('https://api.energy-charts.info/price', [
                'bzn' => 'FR',
                'start' => $start,
            ]);
            $timestamps = $data['unix_seconds'] ?? [];
            $prices = $data['price'] ?? [];
            if (!is_array($timestamps) || !is_array($prices)) {
                throw new \RuntimeException('Invalid price history payload');
            }

            $daily = [];
            foreach ($timestamps as $i => $ts) {
                if (!isset($prices[$i])) {
                    continue;
                }

                $dt = (new \DateTimeImmutable('@' . (int) $ts))->setTimezone($tz);
                $day = $dt->format('d/m');
                if (!isset($daily[$day])) {
                    $daily[$day] = ['sum' => 0.0, 'count' => 0];
                }
                $daily[$day]['sum'] += (float) $prices[$i] / 1000;
                ++$daily[$day]['count'];
            }

            if (count($daily) > 1) {
                $labels = [];
                $values = [];
                foreach ($daily as $day => $agg) {
                    $labels[] = $day;
                    $values[] = round($agg['sum'] / max($agg['count'], 1), 3);
                }

                return [
                    'labels' => $labels,
                    'values' => $values,
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Price history API failed', ['error' => $e->getMessage()]);
        }

        $labels = [];
        $values = [];
        for ($d = 13; $d >= 0; --$d) {
            $labels[] = (new \DateTimeImmutable(sprintf('-%d days', $d)))->format('d/m');
            $values[] = round(0.13 + ((13 - $d) % 5) * 0.004, 3);
        }

        return ['labels' => $labels, 'values' => $values];
    }

    /**
     * @return array{currentConsumptionMw: int, ecowattColorLabel: string, ecowattMessage: string, historyLabels: list<string>, historyValues: list<float>, source: string}
     */
    private function fetchFrenchGridData(): array
    {
        $currentConsumptionMw = 0;
        $historyLabels = [];
        $historyValues = [];
        $source = 'Fallback reseau FR';

        try {
            $data = $this->requestJson('https://odre.opendatasoft.com/api/explore/v2.1/catalog/datasets/eco2mix-national-tr/records', [
                'select' => 'date_heure,consommation',
                'where' => 'consommation is not null',
                'order_by' => 'date_heure desc',
                'limit' => 192,
            ]);
            $rows = $data['results'] ?? [];
            if (is_array($rows) && $rows !== []) {
                $source = 'RTE ODRÉ eco2mix';
                $first = $rows[0];
                $currentConsumptionMw = (int) ($first['consommation'] ?? 0);

                $rows = array_reverse($rows);
                foreach ($rows as $row) {
                    if (!isset($row['date_heure'], $row['consommation'])) {
                        continue;
                    }
                    $dt = new \DateTimeImmutable((string) $row['date_heure']);
                    $historyLabels[] = $dt->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m H:i');
                    $historyValues[] = (float) $row['consommation'];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Grid eco2mix API failed', ['error' => $e->getMessage()]);
        }

        $ecowattColorLabel = 'Vert';
        $ecowattMessage = 'Pas d alerte.';
        try {
            $data = $this->requestJson('https://odre.opendatasoft.com/api/explore/v2.1/catalog/datasets/nouveau_signal_ecowatt/records', [
                'limit' => 1,
                'order_by' => 'date desc',
            ]);
            $record = $data['results'][0] ?? null;
            if (is_array($record)) {
                $color = (int) ($record['couleur_du_jour'] ?? 1);
                $ecowattColorLabel = match ($color) {
                    3 => 'Rouge',
                    2 => 'Orange',
                    default => 'Vert',
                };
                $ecowattMessage = $this->normalizeMessage((string) ($record['message'] ?? $ecowattMessage));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Ecowatt API failed', ['error' => $e->getMessage()]);
        }

        if ($historyLabels === []) {
            for ($i = 47; $i >= 0; --$i) {
                $historyLabels[] = (new \DateTimeImmutable(sprintf('-%d hours', $i)))->format('d/m H:00');
                $historyValues[] = 52000 + (($i % 12) - 6) * 900;
            }
        }

        return [
            'currentConsumptionMw' => $currentConsumptionMw,
            'ecowattColorLabel' => $ecowattColorLabel,
            'ecowattMessage' => $ecowattMessage,
            'historyLabels' => $historyLabels,
            'historyValues' => $historyValues,
            'source' => $source,
        ];
    }

    /**
    * @return array{labels48h: list<string>, temp48h: list<float>, cloud48h: list<float>, radiation24: list<float>, radiation48: list<float>, currentTemperatureC: float, todayRadiationWhM2: float, source: string}
    */
    private function fetchWeatherData(float $lat, float $lon): array
    {
        try {
            $data = $this->requestJson('https://api.open-meteo.com/v1/forecast', [
                'latitude' => $lat,
                'longitude' => $lon,
                'hourly' => 'temperature_2m,cloud_cover,shortwave_radiation',
                'forecast_days' => 3,
                'timezone' => 'Europe/Paris',
            ]);
            $hourly = $data['hourly'] ?? null;
            if (!is_array($hourly)) {
                throw new \RuntimeException('Invalid weather payload');
            }

            $times = array_slice($hourly['time'] ?? [], 0, 48);
            $temps = array_slice($hourly['temperature_2m'] ?? [], 0, 48);
            $cloud = array_slice($hourly['cloud_cover'] ?? [], 0, 48);
            $rad48 = array_slice($hourly['shortwave_radiation'] ?? [], 0, 48);
            $rad24 = array_slice($rad48, 0, 24);

            if (count($times) >= 24 && count($temps) >= 24 && count($cloud) >= 24) {
                $labels = array_map(static function ($t): string {
                    $dt = new \DateTimeImmutable((string) $t);
                    return $dt->format('d/m H:i');
                }, $times);

                return [
                    'labels48h' => $labels,
                    'temp48h' => array_map(static fn ($v): float => (float) $v, $temps),
                    'cloud48h' => array_map(static fn ($v): float => (float) $v, $cloud),
                    'radiation24' => array_map(static fn ($v): float => (float) $v, $rad24),
                    'radiation48' => array_map(static fn ($v): float => (float) $v, $rad48),
                    'currentTemperatureC' => (float) $temps[0],
                    'todayRadiationWhM2' => array_sum(array_map(static fn ($v): float => (float) $v, $rad24)),
                    'source' => 'Open-Meteo localisation',
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Weather API failed', ['error' => $e->getMessage()]);
        }

        $labels = [];
        $temps = [];
        $cloud = [];
        $radiation24 = [];
        $radiation48 = [];
        for ($i = 0; $i < 48; ++$i) {
            $labels[] = (new \DateTimeImmutable(sprintf('+%d hours', $i)))->format('d/m H:00');
            $temps[] = round(14 + 8 * sin($i / 24 * 2 * M_PI), 1);
            $cloud[] = round(40 + 25 * cos($i / 24 * 2 * M_PI), 1);
            $sun = max(sin(($i - 6) / 12 * M_PI), 0);
            $radiationValue = round($sun * 750, 1);
            $radiation48[] = $radiationValue;
            if ($i < 24) {
                $radiation24[] = $radiationValue;
            }
        }

        return [
            'labels48h' => $labels,
            'temp48h' => $temps,
            'cloud48h' => $cloud,
            'radiation24' => $radiation24,
            'radiation48' => $radiation48,
            'currentTemperatureC' => $temps[0],
            'todayRadiationWhM2' => 4200.0,
            'source' => 'Fallback meteo',
        ];
    }

    /**
     * @param array<string, mixed> $todayPrices
     * @param array<string, mixed> $weather
     *
     * @return array<string, mixed>
     */
    private function buildTomorrowForecast(array $todayPrices, array $weather): array
    {
        $labels = [];
        for ($h = 0; $h < 24; ++$h) {
            $labels[] = sprintf('%02d:00', $h);
        }

        $temps48 = array_values(array_map(static fn ($v): float => (float) $v, $weather['temp48h'] ?? []));
        $cloud48 = array_values(array_map(static fn ($v): float => (float) $v, $weather['cloud48h'] ?? []));
        $radiation48 = array_values(array_map(static fn ($v): float => (float) $v, $weather['radiation48'] ?? []));

        $tomorrowTemps = array_slice($temps48, 24, 24);
        $tomorrowCloud = array_slice($cloud48, 24, 24);
        $tomorrowRadiation = array_slice($radiation48, 24, 24);

        if (count($tomorrowTemps) < 24) {
            $tomorrowTemps = array_pad($tomorrowTemps, 24, (float) ($temps48[0] ?? 16.0));
        }
        if (count($tomorrowCloud) < 24) {
            $tomorrowCloud = array_pad($tomorrowCloud, 24, 45.0);
        }
        if (count($tomorrowRadiation) < 24) {
            $tomorrowRadiation = array_pad($tomorrowRadiation, 24, 0.0);
        }

        $loadForecast = $this->projectTomorrowLoadSeries($tomorrowTemps, $tomorrowCloud);
        $pvForecast = array_map(fn ($rad): float => $this->estimateHourlyPv((float) $rad), $tomorrowRadiation);
        $todayPriceValues = is_array($todayPrices['values'] ?? null) ? $todayPrices['values'] : [];
        $priceForecast = $this->forecastTomorrowPriceSeries(array_values(array_map(static fn ($v): float => (float) $v, $todayPriceValues)));

        $netSeries = [];
        for ($i = 0; $i < 24; ++$i) {
            $netSeries[] = round(($pvForecast[$i] ?? 0.0) - ($loadForecast[$i] ?? 0.0), 2);
        }

        $strategy = $this->optimizeTomorrowTrading($labels, $priceForecast, $loadForecast, $pvForecast);
        $ai = $this->getAiPredictionNarrative([
            'site' => 'Camping',
            'labels' => $labels,
            'priceForecastEurKwh' => $priceForecast,
            'loadForecastKwh' => $loadForecast,
            'pvForecastKwh' => $pvForecast,
            'strategy' => [
                'projectedImportKwh' => $strategy['projectedImportKwh'],
                'projectedExportKwh' => $strategy['projectedExportKwh'],
                'projectedBalanceEur' => $strategy['projectedBalanceEur'],
                'bestBuySlots' => $strategy['bestBuySlots'],
                'bestSellSlots' => $strategy['bestSellSlots'],
            ],
        ]);

        return [
            'labels' => $labels,
            'priceForecastEurKwh' => $priceForecast,
            'loadForecastKwh' => $loadForecast,
            'pvForecastKwh' => $pvForecast,
            'netSiteKwh' => $netSeries,
            'strategy' => $strategy,
            'ai' => $ai,
            'source' => 'Modele hybride meteo + profil camping',
        ];
    }

    /**
     * @param list<float> $temps
     * @param list<float> $cloud
     *
     * @return list<float>
     */
    private function projectTomorrowLoadSeries(array $temps, array $cloud): array
    {
        $weekDay = (int) (new \DateTimeImmutable('tomorrow'))->format('N');
        $weekendFactor = $weekDay >= 6 ? 1.12 : 1.0;
        $series = [];

        for ($h = 0; $h < 24; ++$h) {
            $base = $this->estimateHourlyLoad($h);
            $temp = (float) ($temps[$h] ?? 16.0);
            $cloudValue = (float) ($cloud[$h] ?? 45.0);

            $cooling = $temp > 25.0 ? ($temp - 25.0) * 0.16 : 0.0;
            $heating = $temp < 8.0 ? (8.0 - $temp) * 0.11 : 0.0;
            $cloudImpact = $cloudValue > 70.0 ? 0.18 : 0.0;

            $series[] = round(($base + $cooling + $heating + $cloudImpact) * $weekendFactor, 2);
        }

        return $series;
    }

    /**
     * @param list<float> $todayPrices
     *
     * @return list<float>
     */
    private function forecastTomorrowPriceSeries(array $todayPrices): array
    {
        if (count($todayPrices) < 24) {
            $todayPrices = [];
            for ($h = 0; $h < 24; ++$h) {
                $todayPrices[] = round(0.12 + 0.04 * sin(($h - 7) / 24 * 2 * M_PI), 3);
            }
        }

        $dailyAverage = $this->average($todayPrices);
        $forecast = [];
        for ($h = 0; $h < 24; ++$h) {
            $base = (float) ($todayPrices[$h] ?? $dailyAverage);
            $peakFactor = ($h >= 18 && $h <= 21) ? 1.10 : 1.0;
            $nightFactor = ($h >= 1 && $h <= 5) ? 0.94 : 1.0;
            $drift = 0.985 + (0.02 * sin(($h + 3) / 24 * 2 * M_PI));
            $forecast[] = round(max($base * $peakFactor * $nightFactor * $drift, 0.05), 3);
        }

        return $forecast;
    }

    /**
     * @param list<string> $labels
     * @param list<float> $priceForecast
     * @param list<float> $loadForecast
     * @param list<float> $pvForecast
     *
     * @return array<string, mixed>
     */
    private function optimizeTomorrowTrading(array $labels, array $priceForecast, array $loadForecast, array $pvForecast): array
    {
        $sorted = $priceForecast;
        sort($sorted);
        $lowThreshold = $sorted[(int) floor(count($sorted) * 0.30)] ?? 0.10;
        $highThreshold = $sorted[(int) floor(count($sorted) * 0.72)] ?? 0.17;
        $minSpreadForArbitrage = 0.02;

        $sortedAsc = $priceForecast;
        asort($sortedAsc);
        $buySlotIndexes = array_slice(array_keys($sortedAsc), 0, 5);
        $buySlotMap = array_fill_keys(array_map('intval', $buySlotIndexes), true);

        $sortedDesc = $priceForecast;
        arsort($sortedDesc);
        $sellSlotIndexes = array_slice(array_keys($sortedDesc), 0, 5);
        $sellSlotMap = array_fill_keys(array_map('intval', $sellSlotIndexes), true);

        $battery = self::BATTERY_CAPACITY_KWH * 0.4;
        $batteryStart = $battery;
        $reserve = 1.2;
        $chargeLimit = 2.5;
        $dischargeLimit = 2.1;
        $efficiency = 0.92;
        $tradableBatteryKwh = 0.0;

        $buySeries = array_fill(0, 24, 0.0);
        $sellSeries = array_fill(0, 24, 0.0);
        $importSeries = array_fill(0, 24, 0.0);

        $buyHours = [];
        $sellHours = [];
        $importHours = [];
        $totalImport = 0.0;
        $totalExport = 0.0;
        $balance = 0.0;

        for ($i = 0; $i < 24; ++$i) {
            $price = (float) ($priceForecast[$i] ?? 0.0);
            $load = (float) ($loadForecast[$i] ?? 0.0);
            $pv = (float) ($pvForecast[$i] ?? 0.0);
            $surplus = $pv - $load;

            if ($surplus >= 0) {
                $charge = min($surplus, $chargeLimit, max(self::BATTERY_CAPACITY_KWH - $battery, 0.0));
                if ($charge > 0.0) {
                    $battery += $charge * $efficiency;
                    $battery = min($battery, self::BATTERY_CAPACITY_KWH);
                    $tradableBatteryKwh += $charge * $efficiency;
                }

                $exportFromPv = max($surplus - $charge, 0.0);
                $exportFromBattery = 0.0;
                if (isset($sellSlotMap[$i]) && $price >= ($lowThreshold + $minSpreadForArbitrage)) {
                    $exportFromBattery = min(max($battery - $reserve, 0.0), $dischargeLimit, $tradableBatteryKwh);
                    $battery -= $exportFromBattery;
                    $tradableBatteryKwh -= $exportFromBattery;
                    $tradableBatteryKwh = max($tradableBatteryKwh, 0.0);
                }

                $sold = $exportFromPv + $exportFromBattery;
                if ($sold > 0.01) {
                    $sellSeries[$i] = round($sold, 2);
                    $sellHours[] = $labels[$i] ?? sprintf('%02d:00', $i);
                    $totalExport += $sold;
                    $balance += $sold * $price;
                }
            } else {
                $need = abs($surplus);
                $discharge = min(max($battery - $reserve, 0.0), $dischargeLimit, $need / $efficiency);
                if ($discharge > 0.0) {
                    $battery -= $discharge;
                    $tradableBatteryKwh -= min($tradableBatteryKwh, $discharge);
                    $tradableBatteryKwh = max($tradableBatteryKwh, 0.0);
                    $need -= $discharge * $efficiency;
                }

                if ($need > 0.01) {
                    $importSeries[$i] = round($need, 2);
                    $importHours[] = $labels[$i] ?? sprintf('%02d:00', $i);
                    $totalImport += $need;
                    $balance -= $need * $price;
                }
            }

            if (isset($buySlotMap[$i]) && $price <= $lowThreshold && $battery < self::BATTERY_CAPACITY_KWH * 0.95) {
                $gridCharge = min($chargeLimit, max(self::BATTERY_CAPACITY_KWH - $battery, 0.0));
                if ($gridCharge > 0.01) {
                    $battery += $gridCharge * $efficiency;
                    $battery = min($battery, self::BATTERY_CAPACITY_KWH);
                    $tradableBatteryKwh += $gridCharge * $efficiency;
                    $buySeries[$i] = round($gridCharge, 2);
                    $buyHours[] = $labels[$i] ?? sprintf('%02d:00', $i);
                    $totalImport += $gridCharge;
                    $balance -= $gridCharge * $price;
                }
            }
        }

        $bestBuySlots = array_slice($buySlotIndexes, 0, 3);
        $bestSellSlots = array_slice($sellSlotIndexes, 0, 3);

        return [
            'buyHours' => array_values(array_unique($buyHours)),
            'sellHours' => array_values(array_unique($sellHours)),
            'importHours' => array_values(array_unique($importHours)),
            'buySeriesKwh' => $buySeries,
            'sellSeriesKwh' => $sellSeries,
            'importSeriesKwh' => $importSeries,
            'projectedImportKwh' => round($totalImport, 1),
            'projectedExportKwh' => round($totalExport, 1),
            'projectedBalanceEur' => round($balance, 2),
            'batteryStartKwh' => round($batteryStart, 2),
            'batteryEndKwh' => round($battery, 2),
            'tradableBatteryRemainingKwh' => round($tradableBatteryKwh, 2),
            'bestBuySlots' => array_map(fn (int $h): string => sprintf('%02d:00', $h), $bestBuySlots),
            'bestSellSlots' => array_map(fn (int $h): string => sprintf('%02d:00', $h), $bestSellSlots),
            'lowThresholdEurKwh' => round($lowThreshold, 3),
            'highThresholdEurKwh' => round($highThreshold, 3),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{summary: string, actions: list<string>, source: string}
     */
    private function getAiPredictionNarrative(array $payload): array
    {
        $apiUrl = trim((string) ($_ENV['AI_FORECAST_API_URL'] ?? getenv('AI_FORECAST_API_URL') ?: ''));
        $apiKey = trim((string) ($_ENV['AI_FORECAST_API_KEY'] ?? getenv('AI_FORECAST_API_KEY') ?: ''));
        $model = trim((string) ($_ENV['AI_FORECAST_MODEL'] ?? getenv('AI_FORECAST_MODEL') ?: 'gpt-4o-mini'));

        if ($apiUrl !== '' && $apiKey !== '') {
            try {
                $response = $this->httpClient->request('POST', $apiUrl, [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $apiKey,
                        'Content-Type' => 'application/json',
                    ],
                    'json' => [
                        'model' => $model,
                        'temperature' => 0.2,
                        'messages' => [
                            [
                                'role' => 'system',
                                'content' => 'Tu es un analyste energie. Reponds en JSON strict avec les cles summary (string) et actions (array de 3 strings max).',
                            ],
                            [
                                'role' => 'user',
                                'content' => json_encode($payload, JSON_THROW_ON_ERROR),
                            ],
                        ],
                        'response_format' => [
                            'type' => 'json_object',
                        ],
                    ],
                    'timeout' => self::HTTP_TIMEOUT_SECONDS,
                    'max_duration' => self::HTTP_MAX_DURATION_SECONDS,
                ]);

                $data = $response->toArray(false);
                $rawContent = (string) ($data['choices'][0]['message']['content'] ?? '');
                $parsed = json_decode($rawContent, true);
                if (is_array($parsed)) {
                    $actions = $parsed['actions'] ?? [];
                    $cleanActions = is_array($actions) ? array_values(array_filter(array_map('strval', $actions))) : [];

                    return [
                        'summary' => (string) ($parsed['summary'] ?? 'Projection IA disponible.'),
                        'actions' => array_slice($cleanActions, 0, 3),
                        'source' => 'API IA externe',
                    ];
                }
            } catch (\Throwable $e) {
                $this->logger->warning('AI forecast API failed', ['error' => $e->getMessage()]);
            }
        }

        $strategy = is_array($payload['strategy'] ?? null) ? $payload['strategy'] : [];
        $import = (float) ($strategy['projectedImportKwh'] ?? 0.0);
        $export = (float) ($strategy['projectedExportKwh'] ?? 0.0);
        $margin = (float) ($strategy['projectedBalanceEur'] ?? 0.0);
        $buySlots = is_array($strategy['bestBuySlots'] ?? null) ? $strategy['bestBuySlots'] : [];
        $sellSlots = is_array($strategy['bestSellSlots'] ?? null) ? $strategy['bestSellSlots'] : [];

        $summary = sprintf(
            'Modele local: import estime %.1f kWh, export estime %.1f kWh, balance previsionnelle %.2f EUR pour demain.',
            $import,
            $export,
            $margin
        );

        return [
            'summary' => $summary,
            'actions' => [
                sprintf('Programmer la charge batterie sur les creux: %s.', implode(', ', array_slice($buySlots, 0, 3))),
                sprintf('Prioriser la revente sur les pics: %s.', implode(', ', array_slice($sellSlots, 0, 3))),
                'Si la conso depasse le plan, reduire les usages non critiques sur 18h-22h.',
            ],
            'source' => 'Modele local (fallback)',
        ];
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>
     */
    private function requestJson(string $url, array $query): array
    {
        $response = $this->httpClient->request('GET', $url, [
            'query' => $query,
            'timeout' => self::HTTP_TIMEOUT_SECONDS,
            'max_duration' => self::HTTP_MAX_DURATION_SECONDS,
        ]);

        return $response->toArray(false);
    }

    /**
     * @param list<string> $labels
     * @param list<float> $prices
     * @param list<float> $radiation24
     *
     * @return array<string, mixed>
     */
    private function buildArbitragePlan(array $labels, array $prices, array $radiation24): array
    {
        if (count($labels) < 24 || count($prices) < 24) {
            return [
                'buyHours' => [],
                'sellHours' => [],
                'estimatedBuyKwh' => 0.0,
                'estimatedSellKwh' => 0.0,
                'estimatedNetEur' => 0.0,
                'lowThresholdEurKwh' => 0.0,
                'highThresholdEurKwh' => 0.0,
                'buySeriesKwh' => array_fill(0, count($labels), 0.0),
                'sellSeriesKwh' => array_fill(0, count($labels), 0.0),
            ];
        }

        $sorted = $prices;
        sort($sorted);
        $lowThreshold = $sorted[(int) floor(count($sorted) * 0.33)] ?? min($prices);
        $highThreshold = $sorted[(int) floor(count($sorted) * 0.70)] ?? max($prices);

        $batteryKwh = self::BATTERY_CAPACITY_KWH * 0.35;
        $chargeLimitPerHour = 2.5;
        $dischargeLimitPerHour = 2.0;
        $roundTripEfficiency = 0.92;

        $buyHours = [];
        $sellHours = [];
        $buySeries = array_fill(0, count($labels), 0.0);
        $sellSeries = array_fill(0, count($labels), 0.0);

        $totalBought = 0.0;
        $totalSold = 0.0;
        $netEur = 0.0;

        foreach ($labels as $i => $label) {
            $hour = (int) substr($label, 0, 2);
            $price = (float) ($prices[$i] ?? 0.0);
            $radiation = (float) ($radiation24[$i] ?? 0.0);

            $pvKwh = $this->estimateHourlyPv($radiation);
            $loadKwh = $this->estimateHourlyLoad($hour);
            $surplus = $pvKwh - $loadKwh;

            if ($price <= $lowThreshold) {
                $neededToFill = max(self::BATTERY_CAPACITY_KWH - $batteryKwh, 0.0);
                $buyForBattery = min($neededToFill, $chargeLimitPerHour);
                $buyForLoad = max(-$surplus, 0.0);
                $buyKwh = $buyForLoad + $buyForBattery;

                if ($buyKwh > 0.01) {
                    $batteryKwh += $buyForBattery * $roundTripEfficiency;
                    $batteryKwh = min($batteryKwh, self::BATTERY_CAPACITY_KWH);

                    $buyHours[] = $label;
                    $buySeries[$i] = round($buyKwh, 2);
                    $totalBought += $buyKwh;
                    $netEur -= $buyKwh * $price;
                }
                continue;
            }

            if ($price >= $highThreshold) {
                $sellFromPv = max($surplus, 0.0);
                $sellFromBattery = min(max($batteryKwh - 1.0, 0.0), $dischargeLimitPerHour);
                $sellKwh = $sellFromPv + $sellFromBattery;

                if ($sellKwh > 0.01) {
                    $batteryKwh -= $sellFromBattery;
                    $batteryKwh = max($batteryKwh, 0.0);

                    $sellHours[] = $label;
                    $sellSeries[$i] = round($sellKwh, 2);
                    $totalSold += $sellKwh;
                    $netEur += $sellKwh * $price;
                }
            }
        }

        return [
            'buyHours' => array_values(array_unique($buyHours)),
            'sellHours' => array_values(array_unique($sellHours)),
            'estimatedBuyKwh' => round($totalBought, 1),
            'estimatedSellKwh' => round($totalSold, 1),
            'estimatedNetEur' => round($netEur, 2),
            'lowThresholdEurKwh' => round($lowThreshold, 3),
            'highThresholdEurKwh' => round($highThreshold, 3),
            'buySeriesKwh' => $buySeries,
            'sellSeriesKwh' => $sellSeries,
        ];
    }

    private function estimateHourlyPv(float $radiationWhM2): float
    {
        $irradiation = max($radiationWhM2 / 1000, 0.0);
        $performanceRatio = 0.78;

        return round(self::INSTALLED_KWC * $irradiation * $performanceRatio, 2);
    }

    private function estimateHourlyLoad(int $hour): float
    {
        if ($hour >= 18 && $hour <= 22) {
            return 5.8;
        }

        if ($hour >= 7 && $hour <= 10) {
            return 4.3;
        }

        if ($hour >= 0 && $hour <= 5) {
            return 2.2;
        }

        return 3.4;
    }

    private function estimatePvToday(float $todayRadiationWhM2): float
    {
        $irradiationKwhM2 = max($todayRadiationWhM2 / 1000, 0.1);
        $performanceRatio = 0.78;

        return round(self::INSTALLED_KWC * $irradiationKwhM2 * $performanceRatio, 1);
    }

    /**
     * @param list<float> $values
     */
    private function average(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        return array_sum($values) / count($values);
    }

    /**
     * @param list<string> $hours
     * @param list<float> $values
     */
    private function bestHour(array $hours, array $values, bool $max): string
    {
        if ($hours === [] || $values === []) {
            return 'N/A';
        }

        $selected = $max ? max($values) : min($values);
        $index = array_search($selected, $values, true);

        return is_int($index) ? $hours[$index] : 'N/A';
    }

    private function normalizeMessage(string $message): string
    {
        $normalized = str_replace(["â€™", "’", "\n", "\r"], ["'", "'", ' ', ' '], $message);
        $normalized = trim((string) preg_replace('/\s+/', ' ', $normalized));

        return $normalized === '' ? 'Pas d alerte.' : $normalized;
    }
}
