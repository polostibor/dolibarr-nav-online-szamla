<?php
/* Copyright (C) 2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/custom/webshopsync/class/webshopsyncclient.class.php
 * \ingroup webshopsync
 * \brief   HTTP client of the webshop module (dolisync) endpoints.
 *
 * Every request is signed (spec 1.2, section 4):
 *   X-Dolisync-Timestamp: Unix time
 *   X-Dolisync-Nonce:     random hex, single use (the shop keeps it for 5 minutes)
 *   X-Dolisync-Signature: hex HMAC-SHA256( timestamp "\n" nonce "\n" METHOD "\n" path?query "\n" raw body, key )
 * One request at a time (the caller runs the jobs serially); the key is only used for signing, never logged.
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';

/**
 * Client of the dolisync endpoints
 */
class WebshopSyncClient
{
	/** @var string[] Errors of the last request (no secrets) */
	public $errors = array();

	/** @var int HTTP status of the last request */
	public $httpCode = 0;

	/** @var int Number of requests made by this client (a run makes at most ~10) */
	public $requestCount = 0;

	/** @var string Base URL of the endpoint, e.g. https://alubox.test/module/dolisync/api */
	private $baseUrl;

	/** @var string Shared key */
	private $key;

	/**
	 * @param int $shop Shop id (0 = current)
	 */
	public function __construct($shop = 0)
	{
		$this->baseUrl = rtrim(getDolGlobalString('WEBSHOPSYNC_SHOP_URL'), '/');
		$this->key = webshopsyncGetKey($shop);
	}

	/**
	 * Whether URL and key are set.
	 *
	 * @return bool
	 */
	public function isConfigured()
	{
		return $this->baseUrl !== '' && $this->key !== '' && preg_match('#^https?://#i', $this->baseUrl);
	}

	/**
	 * Connection test: GET action=health.
	 *
	 * @return array<string,mixed>|false Response, false on error ($this->errors)
	 */
	public function health()
	{
		return $this->request('GET', 'health');
	}

	/**
	 * Signed request to an action of the endpoint.
	 *
	 * @param string               $method GET or POST
	 * @param string               $action Endpoint action (health, orders, events, customers, stock, prices, document, link)
	 * @param array<string,string> $query  Query parameters besides the action
	 * @param array<string,mixed>|null $body JSON body (POST)
	 * @return array<string,mixed>|false Decoded response with ok = true, false on error
	 */
	public function request($method, $action, $query = array(), $body = null)
	{
		$this->errors = array();
		$this->httpCode = 0;
		if (!$this->isConfigured()) {
			$this->errors[] = 'WebshopSyncNotConfigured';
			return false;
		}
		$method = strtoupper($method) === 'POST' ? 'POST' : 'GET';
		$url = $this->baseUrl.(strpos($this->baseUrl, '?') === false ? '?' : '&').http_build_query(array_merge(array('action' => $action), $query), '', '&', PHP_QUERY_RFC3986);
		$raw = $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($raw === false) {
			$this->errors[] = 'JSON encode: '.json_last_error_msg();
			return false;
		}
		$parts = parse_url($url);
		$pathQuery = (isset($parts['path']) ? $parts['path'] : '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
		$ts = (string) time();
		$nonce = bin2hex(random_bytes(16));
		$signature = hash_hmac('sha256', $ts."\n".$nonce."\n".$method."\n".$pathQuery."\n".$raw, $this->key);

		$headers = array(
			'Accept: application/json',
			'X-Dolisync-Timestamp: '.$ts,
			'X-Dolisync-Nonce: '.$nonce,
			'X-Dolisync-Signature: '.$signature,
		);
		if ($method === 'POST') {
			$headers[] = 'Content-Type: application/json; charset=utf-8';
		}

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($ch, CURLOPT_TIMEOUT, max(10, getDolGlobalInt('WEBSHOPSYNC_TIMEOUT', 60)));
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Dolibarr-webshopsync/1.0');
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		$ca = getDolGlobalString('WEBSHOPSYNC_CA_FILE');	// e.g. the local Laragon CA for alubox.test
		if ($ca !== '' && is_readable($ca)) {
			curl_setopt($ch, CURLOPT_CAINFO, $ca);
		}
		if ($method === 'POST') {
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
		}
		$response = curl_exec($ch);
		$this->requestCount++;
		$this->httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlErr = curl_error($ch);
		curl_close($ch);

		if ($response === false) {
			$this->errors[] = 'HTTP: '.$curlErr;
			return false;
		}
		$data = json_decode((string) $response, true);
		if (!is_array($data)) {
			$this->errors[] = 'HTTP '.$this->httpCode.': '.dol_trunc(strip_tags((string) $response), 200);
			return false;
		}
		if ($this->httpCode < 200 || $this->httpCode >= 300 || empty($data['ok'])) {
			$this->errors[] = 'HTTP '.$this->httpCode.': '.(isset($data['error']) ? $data['error'] : '').(isset($data['message']) ? ' – '.$data['message'] : '');
			return false;
		}
		return $data;
	}
}
