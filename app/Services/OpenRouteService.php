<?php

namespace App\Services;

use App\Exceptions\RouteServiceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class OpenRouteService
{
    protected string $apiKey;
    protected string $baseUrl = 'https://api.heigit.org/openrouteservice/v2';

    public function __construct()
    {
        $this->apiKey = (string) config('services.openrouteservice.api_key', '');
    }

    /**
     * Get directions between two points.
     *
     * @param float  $originLat Origin latitude
     * @param float  $originLng Origin longitude
     * @param float  $destLat   Destination latitude
     * @param float  $destLng   Destination longitude
     * @param string $profile   ORS profile (driving-car, foot-walking, etc.)
     * @return array Route in GeoJSON format
     *
     * @throws RouteServiceException
     */
    public function getDirections(
        float $originLat,
        float $originLng,
        float $destLat,
        float $destLng,
        string $profile = 'driving-car'
    ): array {
        if (trim($this->apiKey) === '') {
            throw new RouteServiceException('not_configured', 'Serviço de roteamento não configurado.', 503);
        }

        $url = "{$this->baseUrl}/directions/{$profile}/geojson";

        $payload = [
            'coordinates' => [
                [$originLng, $originLat],
                [$destLng, $destLat],
            ],
            'instructions' => true,
        ];

        try {
            $response = $this->post($url, $payload);

            // 2010 = ponto sem estrada a menos de 350 m: repete sem limite de raio.
            if ($response->failed() && (int) $response->json('error.code') === 2010) {
                $response = $this->post($url, $payload + ['radiuses' => [-1, -1]]);
            }

            if ($response->failed()) {
                throw $this->failureException($response);
            }

            return $this->validateGeoJson($response->json());
        } catch (ConnectionException $e) {
            if ($this->isTimeout($e)) {
                throw new RouteServiceException('routing_timeout', 'Tempo limite excedido ao calcular a rota.', 504, $e);
            }

            throw new RouteServiceException('routing_unavailable', 'Serviço de roteamento indisponível.', 503, $e);
        } catch (RequestException $e) {
            throw $e->response
                ? $this->failureException($e->response)
                : new RouteServiceException('routing_unavailable', 'Serviço de roteamento indisponível.', 503, $e);
        }
    }

    protected function validateGeoJson(mixed $data): array
    {
        if (!is_array($data) || ($data['type'] ?? null) !== 'FeatureCollection') {
            throw new RouteServiceException('invalid_route_response', 'Resposta do serviço de roteamento inválida.', 502);
        }

        $feature = $data['features'][0] ?? null;
        $geometry = is_array($feature) ? ($feature['geometry'] ?? null) : null;

        if (!is_array($feature) || !is_array($geometry) || ($geometry['type'] ?? null) !== 'LineString') {
            throw new RouteServiceException('invalid_route_response', 'Resposta do serviço de roteamento inválida.', 502);
        }

        $coordinates = $geometry['coordinates'] ?? null;
        if (!is_array($coordinates) || count($coordinates) < 2) {
            throw new RouteServiceException('no_route', 'Não foi possível determinar um percurso entre os pontos indicados.', 422);
        }

        foreach ($coordinates as $coordinate) {
            if (!is_array($coordinate) || count($coordinate) < 2
                || !is_numeric($coordinate[0]) || !is_numeric($coordinate[1])
                || !is_finite((float) $coordinate[0]) || !is_finite((float) $coordinate[1])
                || (float) $coordinate[0] < -180 || (float) $coordinate[0] > 180
                || (float) $coordinate[1] < -90 || (float) $coordinate[1] > 90) {
                throw new RouteServiceException('invalid_route_response', 'Resposta do serviço de roteamento inválida.', 502);
            }
        }

        $segment = $feature['properties']['segments'][0] ?? null;
        $distance = is_array($segment) ? ($segment['distance'] ?? null) : null;
        $duration = is_array($segment) ? ($segment['duration'] ?? null) : null;

        if (!is_numeric($distance) || !is_numeric($duration)
            || !is_finite((float) $distance) || !is_finite((float) $duration)) {
            throw new RouteServiceException('invalid_route_response', 'Resposta do serviço de roteamento inválida.', 502);
        }

        if ((float) $distance <= 0 || (float) $duration < 0) {
            throw new RouteServiceException('no_route', 'Não foi possível determinar um percurso entre os pontos indicados.', 422);
        }

        return $data;
    }

    protected function failureException(Response $response): RouteServiceException
    {
        $status = $response->status();
        $json = $response->json();
        $error = is_array($json) ? ($json['error'] ?? null) : null;
        $error = is_array($error) ? $error : [];
        $code = (int) ($error['code'] ?? 0);
        $message = strtolower((string) ($error['message'] ?? ''));

        if ($status === 400) {
            return new RouteServiceException('invalid_route_request', 'Pedido inválido enviado ao serviço de roteamento.', 502);
        }

        if ($status === 401 || $status === 403) {
            return new RouteServiceException('routing_auth_failed', 'Falha de autenticação no serviço de roteamento.', 502);
        }

        if ($status === 410) {
            return new RouteServiceException('deprecated_route_endpoint', 'O serviço de roteamento não está disponível neste endereço.', 503);
        }

        if ($status === 429) {
            return new RouteServiceException('routing_rate_limited', 'Limite de utilização do serviço de roteamento atingido. Tente novamente mais tarde.', 503);
        }

        if ($status === 404 || $code === 2009 || $code === 2010
            || (str_contains($message, 'route') && str_contains($message, 'not found'))) {
            return new RouteServiceException('no_route', 'Não foi possível determinar um percurso entre os pontos indicados.', 422);
        }

        if ($status >= 500 && $status <= 599) {
            return new RouteServiceException('routing_upstream_error', 'Falha temporária do serviço de roteamento. Tente novamente mais tarde.', 502);
        }

        return new RouteServiceException('routing_error', 'Erro ao comunicar com o serviço de roteamento.', 502);
    }

    protected function isTimeout(ConnectionException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'curl error 28');
    }

    protected function post(string $url, array $payload): Response
    {
        $previousTimeLimit = (int) ini_get('max_execution_time');

        if (function_exists('set_time_limit')) {
            set_time_limit(90);
        }

        try {
            return Http::withHeaders([
                'Authorization' => $this->apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(60)->post($url, $payload);
        } finally {
            if (function_exists('set_time_limit') && $previousTimeLimit > 0) {
                set_time_limit($previousTimeLimit);
            }
        }
    }

    /**
     * Get the distance (meters) and duration (seconds) for a route.
     */
    public function getRouteSummary(
        float $originLat,
        float $originLng,
        float $destLat,
        float $destLng,
        string $profile = 'driving-car'
    ): array {
        $geojson = $this->getDirections($originLat, $originLng, $destLat, $destLng, $profile);

        $segment = $geojson['features'][0]['properties']['segments'][0] ?? null;

        if (!$segment) {
            throw new RouteServiceException('invalid_route_response', 'Resposta do serviço de roteamento inválida.', 502);
        }

        return [
            'distance' => $segment['distance'],
            'duration' => $segment['duration'],
        ];
    }
}
