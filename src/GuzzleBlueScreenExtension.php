<?php

declare(strict_types=1);

namespace Daku\Nette\Guzzle;

use GuzzleHttp\Exception\TransferException;
use Nette\DI\CompilerExtension;
use Nette\PhpGenerator\ClassType;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;
use Tracy\Dumper;

/**
 * @property-read \stdClass $config
 */
class GuzzleBlueScreenExtension extends CompilerExtension
{

	/** Max body length in kB, if exceeded it will be truncated. */
	public static float $maxBodyLength = 100;

	public static bool $prettyPrint = true;


	public function getConfigSchema(): Schema
	{
		return Expect::structure([
			'maxBodyLength' => Expect::float(self::$maxBodyLength)->min(0),
			'prettyPrint' => Expect::bool(self::$prettyPrint),
		]);
	}


	public function afterCompile(ClassType $class): void
	{
		// the options must be set at runtime: the extension itself only runs when the container is compiled
		$initialize = $class->getMethod('initialize');
		$initialize->addBody('\\' . self::class . '::$maxBodyLength = ?;', [(float) $this->config->maxBodyLength]);
		$initialize->addBody('\\' . self::class . '::$prettyPrint = ?;', [$this->config->prettyPrint]);
		$initialize->addBody('\Tracy\Debugger::getBlueScreen()->addPanel([\\' . self::class . '::class, \'renderException\']);');
	}


	public static function renderException(?\Throwable $e): ?array
	{
		// Guzzle 7: only RequestException and ConnectException carry the request, RequestException may have a response
		// Guzzle 8: every TransferException carries the request, only ResponseException has a response
		if ($e instanceof TransferException && method_exists($e, 'getRequest')) {
			$request = $e->getRequest();
			$response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
			$methodLine = $request->getMethod() . ' ' . $request->getRequestTarget() . ' HTTP/' . $request->getProtocolVersion() . "\n";
			$statusLine = $response ? 'HTTP/' . $response->getProtocolVersion() . ' ' . $response->getStatusCode() . ' ' . $response->getReasonPhrase() . "\n" : '';
			$panel = '<p><b data-tracy-ref="^+" class="tracy-toggle">Request headers:</b></p><pre class="code">' . htmlspecialchars($methodLine) . self::formatHeaders($request) . '</pre>';
			$panel .= self::renderBody('Request', $request);
			$panel .= '<p><b data-tracy-ref="^+" class="tracy-toggle">Response headers:</b></p><pre class="code">' . htmlspecialchars($statusLine) . self::formatHeaders($response) . '</pre>';
			$panel .= self::renderBody('Response', $response);
			// removed in Guzzle 8
			if (method_exists($e, 'getHandlerContext') && $e->getHandlerContext()) {
				$panel .= '<p><b>Handler context:</b></p>' . Dumper::toHtml($e->getHandlerContext());
			}
			return ['tab' => 'Guzzle', 'panel' => $panel];
		}
		return null;
	}


	/**
	 * Renders the body section followed by the body stream metadata. The metadata is collapsed,
	 * unless reading the body had problems (stream not seekable or not readable).
	 */
	private static function renderBody(string $label, ?MessageInterface $message): string
	{
		// capture the metadata before formatBody() reads the stream, so it shows the original state (eof etc.)
		try {
			$metadata = $message?->getBody()->getMetadata();
		} catch (\Throwable $e) {
			$metadata = get_class($e) . ': ' . $e->getMessage();
		}

		$html = '<p><b data-tracy-ref="^+" class="tracy-toggle">' . $label . ' body:</b></p><pre class="code">' . self::formatBody($message, $problem) . '</pre>';
		if ($message) {
			$collapsed = $problem ? '' : ' tracy-collapsed';
			$html .= '<p><b data-tracy-ref="^+" class="tracy-toggle' . $collapsed . '">' . $label . ' body stream metadata:</b></p>'
				. '<div class="' . trim($collapsed) . '">' . Dumper::toHtml($metadata) . '</div>';
		}
		return $html;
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


	/**
	 * @param bool|null $problem set to true when the stream is not seekable or could not be read
	 */
	public static function formatBody(?MessageInterface $message, ?bool &$problem = null): string
	{
		$problem = false;
		if (!$message) {
			return '<i>Unknown</i>';
		}

		// don't trust getSize() === 0 for an early return, e.g. socket streams report 0
		$body = $message->getBody();
		try {
			if ($body->isSeekable()) {
				$body->rewind();
				$incomplete = false;
			} else {
				$problem = true;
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
			$problem = true;
			return '<i>Unknown - unable to read body stream (' . htmlspecialchars(get_class($e) . ': ' . $e->getMessage()) . ')</i>';
		}

		if ($content === '') {
			return $incomplete ? '<i>Body stream was already read and is not seekable</i>' : '<i>Empty</i>';
		}

		if (!preg_match('//u', $content) || preg_match('/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u', $content)) {
			return '<i>Unprintable content</i>';
		}

		if (self::$prettyPrint && str_contains($message->getHeaderLine('Content-Type'), 'application/json')) {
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
