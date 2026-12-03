<?php

declare(strict_types=1);

namespace Drupal\universally_drupal;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Runs the server-to-server OAuth device flow and manages the public script.
 */
final class Connection {

  /**
   * State key for the public script and its project identity.
   */
  public const INSTALLATION_STATE = 'universally_drupal.installation';

  /**
   * Cache tag used by pages that may attach the script.
   */
  public const CACHE_TAG = 'universally_drupal_installation';

  /**
   * State key for the connection generation shared by all site administrators.
   */
  private const GENERATION = 'universally_drupal.generation';

  /**
   * Private temp-store collection for a Drupal administrator's pending grant.
   */
  private const TEMP_STORE = 'universally_drupal';

  /**
   * Lock used to serialize changes to the site-wide connection.
   */
  private const LOCK = 'universally_drupal.connection';

  /**
   * Stable OAuth public client identifier.
   */
  private const CLIENT_ID = 'universally-drupal';

  /**
   * OAuth scope limited to this project's public installation settings.
   */
  private const SCOPE = 'drupal:install';

  /**
   * Creates the connection service with Drupal storage and the HTTP client.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   Server-side HTTP client for OAuth and configuration requests.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStores
   *   Storage that isolates pending grants by Drupal account.
   * @param \Drupal\Core\State\StateInterface $state
   *   Local installation state, excluded from configuration exports.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   Serializes polls and disconnection across administrators.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cache
   *   Invalidates rendered pages when the script is added or removed.
   */
  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly PrivateTempStoreFactory $tempStores,
    private readonly StateInterface $state,
    private readonly LockBackendInterface $lock,
    private readonly CacheTagsInvalidatorInterface $cache,
  ) {}

  /**
   * Returns the installation when its script URL has a trusted origin.
   */
  public function installation(): ?array {
    $record = $this->state->get(self::INSTALLATION_STATE);
    return is_array($record) && $this->validScriptUrl($record['script_url'] ?? '') ? $record : NULL;
  }

  /**
   * Returns only the browser-facing fields of the current user's pending grant.
   */
  public function pending(): ?array {
    $record = $this->getPending();
    if ($record === NULL) {
      return NULL;
    }
    return array_intersect_key($record, array_flip([
      'user_code',
      'verification_uri',
      'verification_uri_complete',
      'next_poll',
    ]));
  }

  /**
   * Starts a grant for the hostname and stores its private device code.
   */
  public function start(string $host, string $siteName): bool {
    if (!$this->lock->acquire(self::LOCK, 20.0)) {
      return FALSE;
    }
    try {
      $this->state->resetCache();
      $reply = $this->request('POST', '/oauth/device-authorization', [
        'form_params' => [
          'client_id' => self::CLIENT_ID,
          'scope' => self::SCOPE,
          'site_domain' => $host,
          'site_name' => mb_substr($siteName, 0, 100),
        ],
      ]);
      $body = $reply['body'];
      $verification = rtrim(Settings::get('universally_drupal_app_origin', 'https://app.universally.com'), '/') . '/drupal/authorize';
      $code = $body['user_code'] ?? '';
      if ($reply['status'] !== 200 || !is_string($code) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/D', $code) ||
        ($body['verification_uri'] ?? NULL) !== $verification ||
        ($body['verification_uri_complete'] ?? NULL) !== $verification . '#request=' . $code ||
        !is_string($body['device_code'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $body['device_code'])) {
        return FALSE;
      }
      $interval = max(5, (int) ($body['interval'] ?? 5));
      $generation = $this->state->get(self::GENERATION, 0) + 1;
      $this->tempStores->get(self::TEMP_STORE)->set('pending', [
        'device_code' => $body['device_code'],
        'user_code' => $code,
        'verification_uri' => $verification,
        'verification_uri_complete' => $body['verification_uri_complete'],
        'host' => $host,
        'expires_at' => time() + min(600, (int) ($body['expires_in'] ?? 0)),
        'next_poll' => time() + $interval,
        'interval' => $interval,
        'generation' => $generation,
      ]);
      $this->state->set(self::GENERATION, $generation);
      return TRUE;
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * Polls for approval and installs the authorized script configuration.
   */
  public function poll(string $host): string {
    if (!$this->lock->acquire(self::LOCK, 20.0)) {
      return 'pending';
    }
    try {
      $this->state->resetCache();
      $record = $this->getPending();
      $store = $this->tempStores->get(self::TEMP_STORE);
      if ($record === NULL || $record['host'] !== $host) {
        $store->delete('pending');
        return 'expired';
      }
      if ($record['next_poll'] > time()) {
        return 'pending';
      }
      $reply = $this->request('POST', '/oauth/token', [
        'form_params' => [
          'client_id' => self::CLIENT_ID,
          'device_code' => $record['device_code'],
          'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        ],
      ]);
      $body = $reply['body'];
      $error = $body['error'] ?? NULL;
      if (in_array($error, ['authorization_pending', 'slow_down'], TRUE) || $reply['status'] === 0 || $reply['status'] >= 500) {
        if ($error === 'slow_down' || $reply['status'] === 0 || $reply['status'] >= 500) {
          $record['interval'] += 5;
        }
        $record['next_poll'] = time() + $record['interval'];
        $store->set('pending', $record);
        return 'pending';
      }
      $store->delete('pending');
      if ($error === 'access_denied') {
        return 'denied';
      }
      if ($error === 'expired_token' || $error === 'invalid_grant') {
        return 'expired';
      }
      $token = $body['access_token'] ?? NULL;
      if ($reply['status'] !== 200 || ($body['token_type'] ?? NULL) !== 'Bearer' || ($body['scope'] ?? NULL) !== self::SCOPE ||
        !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return 'failed';
      }

      $config = $this->request('GET', '/installation', ['headers' => ['Authorization' => 'Bearer ' . $token]]);
      $install = $config['body'];
      if ($config['status'] !== 200 || ($install['domain'] ?? NULL) !== $host ||
        !is_string($install['project_name'] ?? NULL) || !is_string($install['project_id'] ?? NULL) ||
        !$this->validScriptUrl($install['script_url'] ?? '')) {
        return 'failed';
      }
      $this->state->set(self::INSTALLATION_STATE, [
        'project_id' => $install['project_id'],
        'project_name' => $install['project_name'],
        'domain' => $host,
        'script_url' => $install['script_url'],
      ]);
      $this->cache->invalidateTags([self::CACHE_TAG]);
      return 'connected';
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * Cancels the current grant and optionally removes the installed script.
   */
  public function clear(bool $disconnect): bool {
    if (!$this->lock->acquire(self::LOCK, 20.0)) {
      return FALSE;
    }
    try {
      $this->state->resetCache();
      $this->state->set(self::GENERATION, $this->state->get(self::GENERATION, 0) + 1);
      $this->tempStores->get(self::TEMP_STORE)->delete('pending');
      if ($disconnect) {
        $this->state->delete(self::INSTALLATION_STATE);
        $this->cache->invalidateTags([self::CACHE_TAG]);
      }
      return TRUE;
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * Returns an unexpired grant for the current connection generation.
   */
  private function getPending(): ?array {
    $record = $this->tempStores->get(self::TEMP_STORE)->get('pending');
    if (!is_array($record) || $record['expires_at'] <= time() || $record['generation'] !== $this->state->get(self::GENERATION, 0)) {
      return NULL;
    }
    return $record;
  }

  /**
   * Accepts exactly one pinned origin and the Universally public script path.
   */
  private function validScriptUrl(mixed $value): bool {
    $origin = rtrim(Settings::get('universally_drupal_scripts_origin', 'https://scripts.universally.com'), '/');
    return is_string($value) && preg_match('~^' . preg_quote($origin, '~') . '/p/[a-f0-9]{32}/s\.js$~D', $value) === 1;
  }

  /**
   * Makes a bounded server request and never follows an HTTP redirect.
   */
  private function request(string $method, string $path, array $options): array {
    $base = rtrim(Settings::get('universally_drupal_api_origin', 'https://api.universally.com'), '/');
    $options['headers']['Accept'] = 'application/json';
    try {
      $response = $this->httpClient->request($method, $base . '/drupal' . $path, $options + [
        'http_errors' => FALSE,
        'timeout' => 6,
        'connect_timeout' => 3,
        'allow_redirects' => FALSE,
        'stream' => TRUE,
      ]);
      $body = json_decode($response->getBody()->read(8192), TRUE);
      return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }
    catch (GuzzleException | \RuntimeException) {
      return ['status' => 0, 'body' => []];
    }
  }

}
