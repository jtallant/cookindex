<?php

namespace DDI;

class BlsClient
{
    private string $apiKey;

    public function __construct(string $apiKey)
    {
        $this->apiKey = $apiKey;
    }

    /** The v2 API rejects any single request spanning more than 20 years. */
    private const MAX_YEARS_PER_REQUEST = 20;

    /**
     * @param string[] $seriesIds
     * @return array<string, TimeSeries>
     */
    public function fetch(array $seriesIds): array
    {
        $currentYear = (int) date('Y');

        return $this->fetchRange($seriesIds, $currentYear - 2, $currentYear);
    }

    /**
     * Fetch an arbitrary year range, splitting into as many requests as the
     * API's 20-year limit requires and merging the results.
     *
     * @param string[] $seriesIds
     * @return array<string, TimeSeries>
     */
    public function fetchRange(array $seriesIds, int $startYear, int $endYear): array
    {
        $merged = [];

        for ($from = $startYear; $from <= $endYear; $from += self::MAX_YEARS_PER_REQUEST) {
            $to = min($from + self::MAX_YEARS_PER_REQUEST - 1, $endYear);

            foreach ($this->fetchChunk($seriesIds, $from, $to) as $id => $series) {
                $merged[$id] = isset($merged[$id])
                    ? new TimeSeries($merged[$id]->points() + $series->points())
                    : $series;
            }
        }

        return $merged;
    }

    /**
     * @param string[] $seriesIds
     * @return array<string, TimeSeries>
     */
    private function fetchChunk(array $seriesIds, int $startYear, int $endYear): array
    {
        $payload = json_encode([
            'seriesid' => $seriesIds,
            'startyear' => (string) $startYear,
            'endyear' => (string) $endYear,
            'registrationkey' => $this->apiKey,
        ]);

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload,
            ],
        ]);

        $response = @file_get_contents('https://api.bls.gov/publicAPI/v2/timeseries/data/', false, $context);
        if ($response === false) return [];

        $parsed = json_decode($response, true);
        if (!isset($parsed['Results']['series'])) return [];

        $result = [];
        foreach ($parsed['Results']['series'] as $s) {
            $result[$s['seriesID']] = TimeSeries::fromBls($s['data']);
        }

        return $result;
    }
}
