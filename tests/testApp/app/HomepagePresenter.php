<?php

declare(strict_types=1);

namespace Daku\Nette\Guzzle\Tests\TestApp;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Nette\Application\UI\Presenter;
use Nette\Utils\Json;
use Nette\Utils\JsonException;

class HomepagePresenter extends Presenter
{

	public function renderDefault()
	{
		echo '<a target="_blank" href="' . $this->link('json') . '">JSON</a> | ';
		echo '<a target="_blank" href="' . $this->link('jsonUnexpected') . '">JSON unexpected</a><br>';
	}

	public function renderJson()
	{
		$client = new Client;
		$request = new Request('GET', 'http://httpbin.org/json');
		$response = $client->send($request);
		throw BadResponseException::create($request, $response);
	}


	public function renderJsonUnexpected()
	{
		$client = new Client;
		$request = new Request('GET', 'http://httpbin.org/status/200');
		$response = $client->send($request);

		try {
			$data = Json::decode($response->getBody()->getContents(), true);
		} catch (JsonException $e) {
			$requestException = RequestException::create($request, $response, $e);
			throw new \Exception('JSON decode failed', 0, $requestException);
		}

		if (!isset($data['foo']['bar'])) {
			$requestException = RequestException::create($request, $response);
			throw new \Exception('Unexpected data', 0, $requestException);
		}
	}

}
