<?php

namespace Pcuser42\ViteAssetLoader\Test\TestCase\View\Helper;

use Cake\Http\ServerRequest;
use Cake\Routing\Router;
use Cake\TestSuite\TestCase;
use Cake\View\View;
use DOMDocument;
use DOMNamedNodeMap;
use DOMNode;
use Exception;
use Pcuser42\ViteAssetLoader\View\Helper\AssetHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('AssetHelper')]
class AssetHelperTest extends TestCase {
	private ?AssetHelper $helper = null;

	private ?string $root = null;

	private function checkHtmlForScripts(string $html, string $base = ''): void {
		$dom = new DOMDocument();
		$dom->loadHTML($html);

		$scripts = $dom->getElementsByTagName("script");
		$this->assertEquals(2, $scripts->count());

		$loaded = [];
		for ($i = 0; $i < $scripts->length; ++$i) {
			/** @var DOMNode $script */
			$script = $scripts->item($i);
			$this->assertNotNull($script->attributes);

			/** @var DOMNamedNodeMap $attributes */
			$attributes = $script->attributes;

			/** @var DOMNode $src */
			$src = $attributes->getNamedItem('src');
			$this->assertNotNull($src);

			$this->assertSame('module', $attributes->getNamedItem('type')?->textContent, 'Scripts are loaded as modules');

			$text     = $src->textContent;
			$loaded[] = $text;

			if ($text === $base . '/dist/main.js') {
				/** @var DOMNode $integrity */
				$integrity = $attributes->getNamedItem('integrity');
				$this->assertNotNull($integrity);

				$this->assertTrue($integrity->textContent === 'hash-main', 'Asset #1 has correct Integrity');
			}

			if ($text === $base . '/dist/runtime.js') {
				$this->assertNull($attributes->getNamedItem('integrity'), 'Asset #2 has no Integrity');
			}
		}

		$this->assertSame([$base . '/dist/main.js', $base . '/dist/runtime.js'], $loaded, 'Scripts loaded in order');

		$preloads = $this->getLinks($html, 'modulepreload');
		$this->assertCount(1, $preloads, 'Imported chunk is preloaded');
		$this->assertSame($base . '/dist/vendors.js', $preloads[0]->attributes->getNamedItem('href')?->textContent);
		$this->assertSame('hash-vendors', $preloads[0]->attributes->getNamedItem('integrity')?->textContent);
	}

	/**
	 * @return list<DOMNode>
	 */
	private function getLinks(string $html, string $rel): array {
		$dom = new DOMDocument();
		$dom->loadHTML($html);

		$links = [];
		foreach ($dom->getElementsByTagName('link') as $link) {
			if ($link->attributes?->getNamedItem('rel')?->textContent === $rel) {
				$links[] = $link;
			}
		}

		return $links;
	}

	private function checkHtmlForStyles(string $html, string $base = ''): void {
		$styles = $this->getLinks($html, 'stylesheet');
		$this->assertCount(1, $styles);

		/** @var DOMNode $href */
		$href = $styles[0]->attributes->getNamedItem('href');
		$this->assertNotNull($href);

		$this->assertSame($base . '/dist/main.css', $href->textContent, 'Style Loaded');
	}

	/**
	 * Here we instantiate our helper
	 */
	protected function setUp(): void {
		parent::setUp();
		$View = new View();

		$findRoot = static function ($root) : string {
			do {
				$lastRoot = $root;
				$root     = dirname($root);
				if (is_dir($root . '/vendor/cakephp/cakephp')) {
					return $root;
				}
			} while ($root !== $lastRoot);

			throw new Exception("Cannot find the root of the application, unable to run tests");
		};

		$this->root = $findRoot(__FILE__);

		$this->helper = new AssetHelper($View, [
			'entrypointFile' => $this->root . DS . 'tests' . DS . 'entrypoints.json',
		]);
	}

	#[TestDox('loads js entries correctly')]
	public function testLoadJsEntry(): void {
		$html = $this->helper->loadEntry('main');

		$this->checkHtmlForScripts($html);
		$this->checkHtmlForStyles($html);
	}

	#[TestDox('loads css entries correctly')]
	public function testLoadCssEntry(): void {
		$html = $this->helper->loadEntry('main');

		$this->checkHtmlForStyles($html);
	}

	#[TestDox('loads deferred js entries correctly')]
	public function testGetDeferredJsEntries(): void {
		$this->helper->loadEntryDeferred('main');

		$html = $this->helper->getDeferredEntries('js');
		$this->checkHtmlForScripts($html);
	}

	#[TestDox('loads deferred css entries correctly')]
	public function testGetDeferredCssEntries(): void {
		$this->helper->loadEntryDeferred('main');

		$html = $this->helper->getDeferredEntries('css');
		$this->checkHtmlForStyles($html);
		$this->assertSame([], $this->getLinks($html, 'modulepreload'), 'Preloads are output with scripts');
	}

	#[TestDox('prefixes asset URLs with the application base path')]
	public function testAppliesBasePath(): void {
		$request = new ServerRequest(['base' => '/myapp', 'webroot' => '/myapp/']);
		Router::setRequest($request);

		$helper = new AssetHelper(new View($request), [
			'entrypointFile' => $this->root . DS . 'tests' . DS . 'entrypoints.json',
		]);

		$html = $helper->loadEntry('main');

		$this->checkHtmlForScripts($html, '/myapp');
		$this->checkHtmlForStyles($html, '/myapp');
	}

	#[TestDox('leaves absolute asset URLs unchanged')]
	public function testLeavesAbsoluteUrls(): void {
		$manifestFile = tempnam(sys_get_temp_dir(), 'entrypoints-');
		$this->assertNotFalse($manifestFile);
		file_put_contents($manifestFile, '{"entryPoints":{"main":{"js":["https://cdn.example.com/build/main.js"],"css":["https://cdn.example.com/build/main.css"]}}}');

		try {
			$helper = new AssetHelper(new View(), ['entrypointFile' => $manifestFile]);
			$html   = $helper->loadEntry('main');

			$this->assertStringContainsString('src="https://cdn.example.com/build/main.js"', $html);
			$this->assertStringContainsString('href="https://cdn.example.com/build/main.css"', $html);
		} finally {
			unlink($manifestFile);
		}
	}

	#[TestDox('does not duplicate the base path when the build includes it')]
	public function testDoesNotDuplicateBasePath(): void {
		$request = new ServerRequest(['base' => '/myapp', 'webroot' => '/myapp/']);
		Router::setRequest($request);

		$manifestFile = tempnam(sys_get_temp_dir(), 'entrypoints-');
		$this->assertNotFalse($manifestFile);
		file_put_contents($manifestFile, '{"entryPoints":{"main":{"js":["myapp/dist/main.js"]}}}');

		try {
			$helper = new AssetHelper(new View($request), ['entrypointFile' => $manifestFile]);

			$this->assertStringContainsString('src="/myapp/dist/main.js"', $helper->loadEntry('main'));
		} finally {
			unlink($manifestFile);
		}
	}

	#[TestDox('throws an exception if the manifest does not exist')]
	public function testThrowsExceptionWhenManifestDoesNotExist(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Could not load entrypoints file.');

		new AssetHelper(new View(), [
			'entrypointFile' => 'SOMERANDOMPATHTHATDOESNOTEXIST' . DS . 'entrypoints.json',
		]);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function malformedManifestProvider(): array {
		return [
			'empty array'            => ['[]'],
			'empty object'           => ['{}'],
			'null'                   => ['null'],
			'missing entrypoints'    => ['{"publicPath":"/dist/"}'],
			'encore entrypoints'     => ['{"entrypoints":{"main":{"js":["/dist/main.js"]}}}'],
			'scalar entrypoints'     => ['{"entryPoints":"main"}'],
			'scalar entry'           => ['{"entryPoints":{"main":"main.js"}}'],
			'scalar asset list'      => ['{"entryPoints":{"main":{"js":"main.js"}}}'],
			'non-string asset'       => ['{"entryPoints":{"main":{"js":[123]}}}'],
			'non-list asset list'    => ['{"entryPoints":{"main":{"js":{"a":"main.js"}}}}'],
			'scalar preload list'    => ['{"entryPoints":{"main":{"preload":"vendors.js"}}}'],
			'non-string dynamic'     => ['{"entryPoints":{"main":{"dynamic":[false]}}}'],
			'scalar integrity'       => ['{"entryPoints":{},"integrity":"hash"}'],
			'non-string integrity'   => ['{"entryPoints":{},"integrity":{"/main.js":123}}'],
		];
	}

	#[DataProvider('malformedManifestProvider')]
	public function testThrowsExceptionWhenManifestStructureIsInvalid(string $manifest): void {
		$manifestFile = tempnam(sys_get_temp_dir(), 'entrypoints-');
		$this->assertNotFalse($manifestFile);
		file_put_contents($manifestFile, $manifest);

		try {
			$this->expectException(\Exception::class);
			$this->expectExceptionMessage('Could not parse entrypoints file.');

			new AssetHelper(new View(), ['entrypointFile' => $manifestFile]);
		} finally {
			unlink($manifestFile);
		}
	}

	#[TestDox('loadEntry throws an exception if the specified entry does not exist')]
	public function testThrowsExceptionWhenEntryDoesNotExist(): void {
		$this->expectException(\Exception::class);

		$this->helper->loadEntry('notexistent');
	}

	#[TestDox('loadEntryDeferred throws an exception if the specified entry does not exist')]
	public function testGetDeferredThrowsExceptionWhenEntryDoesNotExist(): void {
		$this->expectException(\Exception::class);

		$this->helper->loadEntryDeferred('notexistent');
	}

	#[TestDox('getDeferredEntries throws an exception if the specified entry does not exist')]
	public function testGetDeferredEntriesThrowsExceptionWhenCalledWithInvalidType(): void {
		$this->expectException(\Exception::class);

		$this->helper->loadEntryDeferred('main');
		$this->helper->getDeferredEntries('docx');
	}

	#[TestDox('getDeferredEntries returns empty string when there are no assets with specified type')]
	public function testGetDeferredEntriesReturnsEmptyStringWhenThereIsNoAssetWithType(): void {
		$this->helper->loadEntryDeferred('nocss');
		$this->assertEmpty($this->helper->getDeferredEntries('css'));
	}

	#[TestDox('throws exception when manifest is not parsable')]
	public function testThrowsExceptionWhenManifestIsNotParsable(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Could not parse entrypoints file.');

		new AssetHelper(new View(), [
			'entrypointFile' => $this->root . DS . 'tests' . DS . 'invalid-entrypoints.json',
		]);
	}
}
