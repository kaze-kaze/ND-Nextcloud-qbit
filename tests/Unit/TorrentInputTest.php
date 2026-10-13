<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Downloader\TorrentInput;

class TorrentInputTest {
	private const PIECE_LENGTH = 16384;

	public function testV1TorrentWithRepeatedPaddingFilesIsAccepted(): void {
		$info = $this->v1MultiFile('bundle', [
			['path' => ['a.bin'], 'length' => 1000],
			['path' => ['.pad', '15384'], 'length' => 15384, 'attr' => 'p'],
			['path' => ['b.bin'], 'length' => 1000],
			['path' => ['.pad', '15384'], 'length' => 15384, 'attr' => 'p'],
			['path' => ['c.bin'], 'length' => 100],
		]);

		$parsed = TorrentInput::parseTorrentBase64(base64_encode($this->bencode(['info' => $info])));

		assert(array_column($parsed['files'], 'path') === ['a.bin', 'b.bin', 'c.bin'], 'Padding files are not content');
		assert($parsed['format'] === 'v1');
	}

	public function testHybridTorrentWithPaddingMatchesItsV2FileTree(): void {
		$info = $this->v1MultiFile('bundle', [
			['path' => ['a.bin'], 'length' => 10000],
			['path' => ['.pad', '6384'], 'length' => 6384, 'attr' => 'p'],
			['path' => ['b.bin'], 'length' => 5000],
		]);
		$info['meta version'] = 2;
		$info['file tree'] = [
			'a.bin' => ['' => ['length' => 10000, 'pieces root' => str_repeat("\1", 32)]],
			'b.bin' => ['' => ['length' => 5000, 'pieces root' => str_repeat("\2", 32)]],
		];

		$parsed = TorrentInput::parseTorrentBase64(base64_encode($this->bencode(['info' => $info])));

		assert($parsed['format'] === 'hybrid');
		assert(count($parsed['hashes']) === 2);
	}

	public function testLegacyEncodedNamesAreAccepted(): void {
		$gbkName = "\xD6\xD0\xCE\xC4";
		$withUtf8 = ['length' => 10, 'name' => $gbkName, 'name.utf-8' => '中文', 'piece length' => self::PIECE_LENGTH, 'pieces' => str_repeat("\0", 20)];
		$parsed = TorrentInput::parseTorrentBase64(base64_encode($this->bencode(['info' => $withUtf8])));
		assert($parsed['name'] === '中文');

		unset($withUtf8['name.utf-8']);
		$legacyOnly = TorrentInput::parseTorrentBase64(base64_encode($this->bencode(['info' => $withUtf8])));
		assert($legacyOnly['name'] === $gbkName, 'The downloader converts legacy names when writing files');

		$withUtf8['name'] = '..';
		try {
			TorrentInput::parseTorrentBase64(base64_encode($this->bencode(['info' => $withUtf8])));
			throw new \Exception('Expected traversal names to stay rejected');
		} catch (InvalidArgumentException) {
			// Expected.
		}
	}

	public function testUnsortedKeysAreAcceptedButDuplicateKeysAreRejected(): void {
		$pieces = str_repeat("\0", 20);
		$unsorted = 'd4:infod4:name4:test12:piece lengthi16384e6:lengthi10e6:pieces20:' . $pieces . 'ee';
		$parsed = TorrentInput::parseTorrentBase64(base64_encode($unsorted));
		assert($parsed['name'] === 'test');
		$infoStart = strlen('d4:info');
		assert($parsed['v1Hash'] === sha1(substr($unsorted, $infoStart, strlen($unsorted) - $infoStart - 1)));

		// aria2 re-encodes the info dictionary with sorted keys and would join a different swarm.
		assert($parsed['canonical'] === false);
		try {
			TorrentInput::assertAria2Supported($parsed);
			throw new \Exception('Expected aria2 to refuse a non-canonical torrent');
		} catch (InvalidArgumentException $e) {
			assert(str_contains($e->getMessage(), 'qBittorrent'));
		}
		$sorted = TorrentInput::parseTorrentBase64(base64_encode('d4:infod6:lengthi10e4:name4:test12:piece lengthi16384e6:pieces20:' . $pieces . 'ee'));
		assert($sorted['canonical'] === true);
		TorrentInput::assertAria2Supported($sorted);

		$duplicate = 'd4:infod6:lengthi10e4:name4:test4:name5:other12:piece lengthi16384e6:pieces20:' . $pieces . 'ee';
		try {
			TorrentInput::parseTorrentBase64(base64_encode($duplicate));
			throw new \Exception('Expected duplicate keys to be rejected');
		} catch (InvalidArgumentException) {
			// Expected.
		}
	}

	public function testV2TorrentWithNumericDirectoryNameIsAccepted(): void {
		$info = [
			'file tree' => ['2024' => ['a.bin' => ['' => ['length' => 5, 'pieces root' => str_repeat("\3", 32)]]]],
			'meta version' => 2,
			'name' => 'year',
			'piece length' => self::PIECE_LENGTH,
		];

		$parsed = TorrentInput::parseTorrentBase64(base64_encode($this->bencode(['info' => $info])));

		assert($parsed['format'] === 'v2');
		assert($parsed['files'] === [['path' => '2024/a.bin', 'size' => 5]]);
	}

	private function v1MultiFile(string $name, array $files): array {
		$total = array_sum(array_column($files, 'length'));
		$entries = [];
		foreach ($files as $file) {
			$entry = ['length' => $file['length'], 'path' => $file['path']];
			if (isset($file['attr'])) {
				$entry['attr'] = $file['attr'];
			}
			$entries[] = $entry;
		}
		return [
			'files' => $entries,
			'name' => $name,
			'piece length' => self::PIECE_LENGTH,
			'pieces' => str_repeat("\0", 20 * (int)ceil($total / self::PIECE_LENGTH)),
		];
	}

	/** Canonical bencode with sorted dictionary keys; numeric-looking keys stay byte strings. */
	private function bencode(mixed $value): string {
		if (is_int($value)) {
			return 'i' . $value . 'e';
		}
		if (is_string($value)) {
			return strlen($value) . ':' . $value;
		}
		if (array_is_list($value) && $value !== []) {
			return 'l' . implode('', array_map(fn (mixed $item): string => $this->bencode($item), $value)) . 'e';
		}
		$keys = array_map('strval', array_keys($value));
		sort($keys, SORT_STRING);
		$encoded = '';
		foreach ($keys as $key) {
			$encoded .= $this->bencode($key) . $this->bencode($value[$key]);
		}
		return 'd' . $encoded . 'e';
	}
}
