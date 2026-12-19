<?php

declare(strict_types=1);

namespace Daku\Nette\Guzzle;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Nette\DI\CompilerExtension;
use Nette\PhpGenerator\ClassType;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;
use Tracy\Dumper;

class GuzzleBlueScreenExtension extends CompilerExtension
{

	/** @var int Max body lenght in kB, if exceeded it will be truncated. */
	public static $maxBodyLength = 100;

	public static $prettyPrint = true;


	public function loadConfiguration()
	{
		$config = $this->validateConfig([
			'maxBodyLength' => self::$maxBodyLength,
			'prettyPrint' => self::$prettyPrint
		]);

		self::$prettyPrint = $config['prettyPrint'];
		self::$maxBodyLength = $config['maxBodyLength'];
	}


	public function afterCompile(ClassType $class)
	{
		$initialize = $class->getMethod('initialize');
		$initialize->addBody("Tracy\Debugger::getBlueScreen()->addPanel(['" . self::class . "', 'renderException']);");
	}


	public static function renderException(?\Throwable $e): ?array
	{
		if ($e instanceof RequestException || $e instanceof ConnectException) {
			$request = $e->getRequest();
			$response = $e instanceof RequestException ? $e->getResponse() : null;
			$methodLine = $request->getMethod() . ' ' . $request->getRequestTarget() . ' HTTP/' . $request->getProtocolVersion() . "\n";
			$statusLine = $response ? 'HTTP/' . $response->getProtocolVersion() . ' ' . $response->getStatusCode() . ' ' . $response->getReasonPhrase() . "\n" : '';
			$panel = '<p><b data-tracy-ref="^+" class="tracy-toggle">Request headers:</b></p><pre class="code">' . htmlspecialchars($methodLine) . self::formatHeaders($request) . '</pre>';
			$panel .= '<p><b data-tracy-ref="^+" class="tracy-toggle">Request body:</b></p><pre class="code">' . self::formatBody($request) . '</pre>';
			$panel .= '<p><b data-tracy-ref="^+" class="tracy-toggle">Response headers:</b></p><pre class="code">' . htmlspecialchars($statusLine) . self::formatHeaders($response) . '</pre>';
			$panel .= '<p><b data-tracy-ref="^+" class="tracy-toggle">Response body:</b></p><pre class="code">' . self::formatBody($response) . '</pre>';
			if ($e->getHandlerContext()) {
				$panel .= '<p><b>Handler context:</b></p>' . Dumper::toHtml($e->getHandlerContext());
			}

			if ($response) {
				$panel .= '<p><b>Response body stream metadata:</b></p>' . Dumper::toHtml($response->getBody()->getMetadata());
			}
			return ['tab' => 'Guzzle', 'panel' => $panel];
		}
		return null;
	}


	public static function formatHeaders(?MessageInterface $message): string
	{
		if (!$message) {
			return '<i>Unknown</i>';
		}

		$return = '';
		foreach ($message->getHeaders() as $name => $values) {
			foreach ($values as $value) {
				$return .= htmlspecialchars("$name: $value") . "\n";
			}
		}
		return $return;
	}


	public static function formatBody(?MessageInterface $message): string
	{
		if (!$message) {
			return '<i>Unknown</i>';
		}

		$body = $message->getBody();
		if ($body->getSize() === 0) {
			return '<i>Empty</i>';
		}

		try {
			if ($body->isSeekable()) {
				$body->rewind();
				$incomplete = false;
			} else {
				$incomplete = $body->tell() !== 0;
			}

			$maxLength = (int) (self::$maxBodyLength * 1024);
			$content = self::readStream($body, $maxLength + 1);
			$truncated = strlen($content) > $maxLength;
			if ($truncated) {
				$content = substr($content, 0, $maxLength);
				// the cut may split a multibyte character, drop its incomplete bytes
				for ($i = 0; $i < 3 && !preg_match('//u', $content); $i++) {
					$content = substr($content, 0, -1);
				}
			}

		} catch (\Throwable $e) {
			return '<i>Unknown - unable to read body stream (' . htmlspecialchars(get_class($e) . ': ' . $e->getMessage()) . ')</i>';
		}

		if ($content === '') {
			return $incomplete ? '<i>Body stream was already read and is not seekable</i>' : '<i>Empty</i>';
		}

		if (!preg_match('//u', $content) || preg_match('/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u', $content)) {
			return '<i>Unprintable content</i>';
		}

		if (self::$prettyPrint && strpos($message->getHeaderLine('Content-Type'), 'application/json') !== false) {
			$content = htmlspecialchars(self::prettyPrintJson($content));

		} else {
			$content = htmlspecialchars($content);
		}

		return ($incomplete ? "<i>(incomplete...)</i>\n\n" : '') . $content . ($truncated ? "\n\n<i>(truncated...)</i>" : '');
	}


	/**
	 * Reads up to $length bytes; works also for streams with unknown size, where read() may return less than requested.
	 */
	private static function readStream(StreamInterface $body, int $length): string
	{
		$content = '';
		while (!$body->eof() && strlen($content) < $length) {
			$chunk = $body->read($length - strlen($content));
			if ($chunk === '') {
				break;
			}
			$content .= $chunk;
		}
		return $content;
	}


	// source: https://stackoverflow.com/a/9776726
	public static function prettyPrintJson(string $json): string
	{
		$result = '';
		$level = 0;
		$inQuotes = false;
		$inEscape = false;
		$endsLineLevel = null;
		$length = strlen($json);

		for ($i = 0; $i < $length; $i++) {
			$char = $json[$i];
			$newLineLevel = null;
			$post = '';
			if ($endsLineLevel !== null) {
				$newLineLevel = $endsLineLevel;
				$endsLineLevel = null;
			}
			if ($inEscape) {
				$inEscape = false;
			} else {
				if ($char === '"') {
					$inQuotes = !$inQuotes;
				} else {
					if (!$inQuotes) {
						switch ($char) {
							case '}':
							case ']':
								$level--;
								$endsLineLevel = null;
								$newLineLevel = $level;
								break;

							case '{':
							case '[':
								$level++;
							case ',':
								$endsLineLevel = $level;
								break;

							case ':':
								$post = ' ';
								break;

							case ' ':
							case "\t":
							case "\n":
							case "\r":
								$char = '';
								$endsLineLevel = $newLineLevel;
								$newLineLevel = null;
								break;
						}
					} else {
						if ($char === '\\') {
							$inEscape = true;
						}
					}
				}
			}
			if ($newLineLevel !== null) {
				$result .= "\n" . str_repeat("    ", $newLineLevel);
			}
			$result .= $char . $post;
		}

		return $result;
	}

}
