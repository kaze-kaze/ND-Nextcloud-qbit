<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Downloader;

use InvalidArgumentException;

/**
 * Parses torrent inputs without trusting paths or metadata supplied by peers.
 */
final class TorrentInput {
	public const MAX_TORRENT_BYTES = 5242880;
	public const MAX_MAGNET_LENGTH = 16384;

	/**
	 * @return array{v1Hash: ?string, v2Hash: ?string, hashes: string[], name: ?string, files: array, raw: null, format: string}
	 */
	public static function parseMagnet(string $magnet): array {
		if ($magnet === '' || strlen($magnet) > self::MAX_MAGNET_LENGTH || preg_match('/[\\x00-\\x1F\\x7F]/', $magnet)) {
			throw new InvalidArgumentException('Invalid or oversized magnet URI');
		}

		$parts = parse_url($magnet);
		if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'magnet' || !isset($parts['query'])) {
			throw new InvalidArgumentException('A magnet URI with a query string is required');
		}

		$v1Hash = null;
		$v2Hash = null;
		foreach (explode('&', (string)$parts['query']) as $parameter) {
			if ($parameter === '') {
				continue;
			}
			[$key, $value] = array_pad(explode('=', $parameter, 2), 2, '');
			if (rawurldecode($key) !== 'xt') {
				continue;
			}

			$topic = rawurldecode($value);
			if (preg_match('/^urn:btih:([a-f0-9]{40})$/iD', $topic, $match)) {
				$hash = strtolower($match[1]);
				if ($v1Hash !== null && $v1Hash !== $hash) {
					throw new InvalidArgumentException('Magnet URI contains conflicting v1 info hashes');
				}
				$v1Hash = $hash;
				continue;
			}

			if (preg_match('/^urn:btih:([a-z2-7]{32})$/iD', $topic, $match)) {
				$hash = self::base32ToHex(strtoupper($match[1]));
				if ($v1Hash !== null && $v1Hash !== $hash) {
					throw new InvalidArgumentException('Magnet URI contains conflicting v1 info hashes');
				}
				$v1Hash = $hash;
				continue;
			}

			if (preg_match('/^urn:btmh:1220([a-f0-9]{64})$/iD', $topic, $match)) {
				$hash = strtolower($match[1]);
				if ($v2Hash !== null && $v2Hash !== $hash) {
					throw new InvalidArgumentException('Magnet URI contains conflicting v2 info hashes');
				}
				$v2Hash = $hash;
			}
		}

		if ($v1Hash === null && $v2Hash === null) {
			throw new InvalidArgumentException('Magnet URI must contain a supported btih or btmh exact topic');
		}

		$hashes = array_values(array_unique(array_filter([$v1Hash, $v2Hash])));
		return [
			'v1Hash' => $v1Hash,
			'v2Hash' => $v2Hash,
			'hashes' => $hashes,
			'name' => null,
			'files' => [],
			'raw' => null,
			'format' => $v1Hash !== null && $v2Hash !== null ? 'hybrid' : ($v1Hash !== null ? 'v1' : 'v2'),
		];
	}

	/**
	 * @return array{v1Hash: ?string, v2Hash: ?string, hashes: string[], name: string, files: array, raw: string, format: string}
	 */
	public static function parseTorrentBase64(string $base64): array {
		$maxEncodedBytes = (int)ceil(self::MAX_TORRENT_BYTES / 3) * 4 + 4;
		if ($base64 === '' || strlen($base64) > $maxEncodedBytes) {
			throw new InvalidArgumentException('Torrent file is empty or exceeds the 5 MiB limit');
		}

		$raw = base64_decode($base64, true);
		if ($raw === false || $raw === '' || strlen($raw) > self::MAX_TORRENT_BYTES) {
			throw new InvalidArgumentException('Torrent must be valid base64 data no larger than 5 MiB');
		}

		$root = (new TorrentBencodeDecoder($raw))->decode();
		if ($root->type !== 'dictionary') {
			throw new InvalidArgumentException('Torrent root must be a bencoded dictionary');
		}
		$infoNode = self::requiredNode($root, 'info', 'Torrent info dictionary is missing');
		if ($infoNode->type !== 'dictionary') {
			throw new InvalidArgumentException('Torrent info must be a dictionary');
		}

		// Older clients store a legacy-encoded (for example GBK) name and add a name.utf-8 copy.
		$name = self::preferredString($infoNode, 'name', 'Torrent name is missing');
		$pieceLength = self::requiredInteger($infoNode, 'piece length', 'Torrent piece length is missing');
		if ($pieceLength <= 0) {
			throw new InvalidArgumentException('Torrent piece length must be positive');
		}

		$metaVersionNode = $infoNode->value['meta version'] ?? null;
		$metaVersion = $metaVersionNode instanceof TorrentBencodeNode && $metaVersionNode->type === 'integer'
			? $metaVersionNode->value
			: null;
		$hasFileTree = isset($infoNode->value['file tree']);
		$hasV2 = $metaVersion === 2 && $hasFileTree;
		if (($metaVersion !== null && $metaVersion !== 2) || ($hasFileTree && !$hasV2) || ($metaVersion === 2 && !$hasFileTree)) {
			throw new InvalidArgumentException('Torrent contains unsupported or incomplete metadata version fields');
		}

		$v1Files = null;
		$v1Hash = null;
		$hasV1Fields = isset($infoNode->value['pieces']) || isset($infoNode->value['length']) || isset($infoNode->value['files']);
		if ($hasV1Fields) {
			$v1Files = self::parseV1Files($infoNode, $name, $pieceLength);
			$v1Hash = sha1(substr($raw, $infoNode->start, $infoNode->end - $infoNode->start));
		}

		$v2Files = null;
		$v2Hash = null;
		if ($hasV2) {
			$v2Files = self::parseV2Files($infoNode->value['file tree'], $name);
			$v2Hash = hash('sha256', substr($raw, $infoNode->start, $infoNode->end - $infoNode->start));
		}

		if ($v1Files === null && $v2Files === null) {
			throw new InvalidArgumentException('Torrent must contain a valid v1 or v2 file layout');
		}
		if ($v1Files !== null && $v2Files !== null && self::canonicalFiles($v1Files) !== self::canonicalFiles($v2Files)) {
			throw new InvalidArgumentException('Hybrid torrent v1 and v2 file layouts do not match');
		}

		$files = $v1Files ?? $v2Files;
		self::assertNoPathCollisions($files);
		$hashes = array_values(array_unique(array_filter([$v1Hash, $v2Hash])));
		$infoBytes = substr($raw, $infoNode->start, $infoNode->end - $infoNode->start);

		return [
			'v1Hash' => $v1Hash,
			'v2Hash' => $v2Hash,
			'hashes' => $hashes,
			'name' => $name,
			'files' => $files,
			'raw' => $raw,
			'format' => $v1Hash !== null && $v2Hash !== null ? 'hybrid' : ($v1Hash !== null ? 'v1' : 'v2'),
			// aria2 re-encodes the info dictionary with sorted keys, so its info hash differs from the
			// hash of a non-canonical original; qBittorrent hashes the original bytes.
			'canonical' => self::encodeCanonical($infoNode) === $infoBytes,
		];
	}

	public static function assertAria2Supported(array $metadata): void {
		if (!is_string($metadata['v1Hash'] ?? null) || !preg_match('/^[a-f0-9]{40}$/D', $metadata['v1Hash'])) {
			throw new InvalidArgumentException('aria2 supports only torrents with a BitTorrent v1 info hash');
		}
		if (($metadata['canonical'] ?? true) !== true) {
			throw new InvalidArgumentException('aria2 cannot use this torrent because its info dictionary is not canonically encoded; use qBittorrent');
		}
	}

	private static function encodeCanonical(TorrentBencodeNode $node): string {
		if ($node->type === 'integer') {
			return 'i' . $node->value . 'e';
		}
		if ($node->type === 'string') {
			return strlen($node->value) . ':' . $node->value;
		}
		if ($node->type === 'list') {
			return 'l' . implode('', array_map(self::encodeCanonical(...), $node->value)) . 'e';
		}
		$keys = array_map('strval', array_keys($node->value));
		sort($keys, SORT_STRING);
		$encoded = '';
		foreach ($keys as $key) {
			$encoded .= strlen($key) . ':' . $key . self::encodeCanonical($node->value[$key]);
		}
		return 'd' . $encoded . 'e';
	}

	/**
	 * Validates a slash-delimited relative path reported by a downloader.
	 */
	public static function validateRelativePath(string $path): string {
		if ($path === '' || str_contains($path, chr(0))) {
			throw new InvalidArgumentException('Torrent file path is empty or contains a null byte');
		}
		$path = str_replace(chr(92), '/', $path);
		if (str_starts_with($path, '/') || preg_match('~^[a-zA-Z]:/~', $path)) {
			throw new InvalidArgumentException('Torrent file path must be relative');
		}
		$segments = explode('/', $path);
		foreach ($segments as $segment) {
			self::validatePathSegment($segment);
		}
		return implode('/', $segments);
	}

	private static function parseV1Files(TorrentBencodeNode $info, string $name, int $pieceLength): array {
		$pieces = self::requiredString($info, 'pieces', 'Torrent piece hashes are missing');
		if (strlen($pieces) % 20 !== 0) {
			throw new InvalidArgumentException('Torrent piece hash data has an invalid length');
		}

		$hasLength = isset($info->value['length']);
		$hasFiles = isset($info->value['files']);
		if ($hasLength === $hasFiles) {
			throw new InvalidArgumentException('Torrent must contain exactly one v1 file layout');
		}

		$files = [];
		$totalLength = 0;
		if ($hasLength) {
			$length = self::requiredInteger($info, 'length', 'Torrent file length is missing');
			if ($length < 0) {
				throw new InvalidArgumentException('Torrent file length cannot be negative');
			}
			$files[] = ['path' => $name, 'size' => $length];
			$totalLength = $length;
		} else {
			$list = $info->value['files'];
			if (!$list instanceof TorrentBencodeNode || $list->type !== 'list' || count($list->value) === 0) {
				throw new InvalidArgumentException('Torrent file list must be a non-empty list');
			}
			foreach ($list->value as $fileNode) {
				if ($fileNode->type !== 'dictionary') {
					throw new InvalidArgumentException('Torrent file entry must be a dictionary');
				}
				$length = self::requiredInteger($fileNode, 'length', 'Torrent file entry has no length');
				if ($length < 0) {
					throw new InvalidArgumentException('Torrent file length cannot be negative');
				}
				self::assertNotSymlink($fileNode);
				$hasUtf8Path = isset($fileNode->value['path.utf-8']);
				$pathNode = self::requiredNode($fileNode, $hasUtf8Path ? 'path.utf-8' : 'path', 'Torrent file entry has no path');
				if ($pathNode->type !== 'list' || count($pathNode->value) === 0) {
					throw new InvalidArgumentException('Torrent file path must contain at least one segment');
				}
				$segments = [];
				foreach ($pathNode->value as $segmentNode) {
					if ($segmentNode->type !== 'string') {
						throw new InvalidArgumentException('Torrent path segment must be a byte string');
					}
					self::validatePathSegment($segmentNode->value, $hasUtf8Path);
					$segments[] = $segmentNode->value;
				}
				// Padding files (BEP 47) align pieces: they count towards the piece total but are
				// never written as content, are absent from v2 file trees and may share names.
				$totalLength += $length;
				if (!self::isPaddingFile($fileNode)) {
					$files[] = ['path' => implode('/', $segments), 'size' => $length];
				}
			}
			if ($files === []) {
				throw new InvalidArgumentException('Torrent contains only padding files');
			}
		}

		$expectedPieceCount = $totalLength === 0 ? 0 : (int)ceil($totalLength / $pieceLength);
		if (strlen($pieces) !== $expectedPieceCount * 20) {
			throw new InvalidArgumentException('Torrent piece hash count does not match its file sizes');
		}
		return $files;
	}

	private static function parseV2Files(TorrentBencodeNode $tree, string $name): array {
		if ($tree->type !== 'dictionary') {
			throw new InvalidArgumentException('Torrent v2 file tree must be a dictionary');
		}
		$files = [];
		self::walkV2Tree($tree, [], $files, $name);
		if ($files === []) {
			throw new InvalidArgumentException('Torrent v2 file tree contains no files');
		}
		return $files;
	}

	private static function walkV2Tree(TorrentBencodeNode $tree, array $prefix, array &$files, string $name): void {
		if ($tree->type !== 'dictionary') {
			throw new InvalidArgumentException('Torrent v2 file tree node must be a dictionary');
		}
		$leaf = $tree->value[''] ?? null;
		if ($leaf !== null) {
			if ($prefix !== [] && count($tree->value) !== 1) {
				throw new InvalidArgumentException('Torrent v2 file tree leaf cannot also contain child entries');
			}
			if (!$leaf instanceof TorrentBencodeNode || $leaf->type !== 'dictionary') {
				throw new InvalidArgumentException('Torrent v2 file leaf must be a dictionary');
			}
			$length = self::requiredInteger($leaf, 'length', 'Torrent v2 file leaf has no length');
			if ($length < 0) {
				throw new InvalidArgumentException('Torrent v2 file length cannot be negative');
			}
			self::assertNotSymlink($leaf);
			$piecesRoot = $leaf->value['pieces root'] ?? null;
			if ($length > 0 && (!$piecesRoot instanceof TorrentBencodeNode || $piecesRoot->type !== 'string' || strlen($piecesRoot->value) !== 32)) {
				throw new InvalidArgumentException('Torrent v2 file leaf has an invalid pieces root');
			}
			$path = $prefix === [] ? $name : implode('/', $prefix);
			$files[] = ['path' => $path, 'size' => $length];
			return;
		}

		if ($tree->value === []) {
			throw new InvalidArgumentException('Torrent v2 file tree contains an empty branch');
		}
		foreach ($tree->value as $segment => $child) {
			// PHP turns numeric dictionary keys such as "2024" into integers.
			$segment = (string)$segment;
			if ($segment === '') {
				throw new InvalidArgumentException('Torrent v2 directory entry has an invalid path segment');
			}
			self::validatePathSegment($segment);
			$nextPrefix = $prefix;
			$nextPrefix[] = $segment;
			self::walkV2Tree($child, $nextPrefix, $files, $name);
		}
	}

	private static function assertNoPathCollisions(array $files): void {
		$paths = [];
		foreach ($files as $file) {
			// Every segment was validated while parsing, including legacy-encoded v1 names.
			$path = (string)$file['path'];
			if (isset($paths[$path])) {
				throw new InvalidArgumentException('Torrent contains duplicate file paths');
			}
			$paths[$path] = true;
		}
		foreach (array_keys($paths) as $path) {
			$segments = explode('/', $path);
			array_pop($segments);
			$prefix = '';
			foreach ($segments as $segment) {
				$prefix = $prefix === '' ? $segment : $prefix . '/' . $segment;
				if (isset($paths[$prefix])) {
					throw new InvalidArgumentException('Torrent file path collides with a directory path');
				}
			}
		}
	}

	private static function canonicalFiles(array $files): array {
		usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
		return $files;
	}

	private static function assertNotSymlink(TorrentBencodeNode $node): void {
		$attr = $node->value['attr'] ?? null;
		if ($attr instanceof TorrentBencodeNode && $attr->type === 'string' && str_contains($attr->value, 'l')) {
			throw new InvalidArgumentException('Torrent symlink entries are not supported');
		}
	}

	private static function isPaddingFile(TorrentBencodeNode $node): bool {
		$attr = $node->value['attr'] ?? null;
		return $attr instanceof TorrentBencodeNode && $attr->type === 'string' && str_contains($attr->value, 'p');
	}

	/**
	 * Returns "<key>.utf-8" when present, otherwise "<key>". A legacy-encoded value is
	 * accepted without UTF-8 validation because the downloader converts names it writes.
	 */
	private static function preferredString(TorrentBencodeNode $node, string $key, string $message): string {
		if (isset($node->value[$key . '.utf-8'])) {
			$value = self::requiredString($node, $key . '.utf-8', $message);
			self::validatePathSegment($value);
			return $value;
		}
		$value = self::requiredString($node, $key, $message);
		self::validatePathSegment($value, false);
		return $value;
	}

	private static function requiredNode(TorrentBencodeNode $node, string $key, string $message): TorrentBencodeNode {
		$value = $node->value[$key] ?? null;
		if (!$value instanceof TorrentBencodeNode) {
			throw new InvalidArgumentException($message);
		}
		return $value;
	}

	private static function requiredString(TorrentBencodeNode $node, string $key, string $message): string {
		$value = self::requiredNode($node, $key, $message);
		if ($value->type !== 'string') {
			throw new InvalidArgumentException($message);
		}
		return $value->value;
	}

	private static function requiredInteger(TorrentBencodeNode $node, string $key, string $message): int {
		$value = self::requiredNode($node, $key, $message);
		if ($value->type !== 'integer') {
			throw new InvalidArgumentException($message);
		}
		return $value->value;
	}

	private static function validatePathSegment(string $segment, bool $requireUtf8 = true): void {
		if ($segment === '' || $segment === '.' || $segment === '..' || strlen($segment) > 255 || str_contains($segment, '/') || str_contains($segment, chr(92)) || preg_match('/[\x00-\x1F\x7F]/', $segment) || ($requireUtf8 && preg_match('//u', $segment) !== 1)) {
			throw new InvalidArgumentException('Torrent contains an invalid file path segment');
		}
	}

	private static function base32ToHex(string $base32): string {
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
		$bits = '';
		for ($index = 0, $length = strlen($base32); $index < $length; $index++) {
			$value = strpos($alphabet, $base32[$index]);
			if ($value === false) {
				throw new InvalidArgumentException('Magnet URI contains an invalid base32 info hash');
			}
			$bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
		}
		$bytes = '';
		for ($index = 0, $length = strlen($bits) - 7; $index < $length; $index += 8) {
			$bytes .= chr(bindec(substr($bits, $index, 8)));
		}
		if (strlen($bytes) !== 20) {
			throw new InvalidArgumentException('Magnet URI contains an invalid base32 info hash');
		}
		return bin2hex($bytes);
	}
}

final class TorrentBencodeNode {
	public function __construct(
		public readonly string $type,
		public readonly mixed $value,
		public readonly int $start,
		public readonly int $end
	) {
	}
}

final class TorrentBencodeDecoder {
	private int $offset = 0;
	private int $nodeCount = 0;
	private int $length;

	public function __construct(private readonly string $data) {
		$this->length = strlen($data);
	}

	public function decode(): TorrentBencodeNode {
		$node = $this->decodeValue(0);
		if ($this->offset !== $this->length) {
			throw new InvalidArgumentException('Torrent contains trailing bencoded data');
		}
		return $node;
	}

	private function decodeValue(int $depth): TorrentBencodeNode {
		if ($depth > 64 || ++$this->nodeCount > 500000 || $this->offset >= $this->length) {
			throw new InvalidArgumentException('Torrent bencode structure exceeds parser limits');
		}
		$start = $this->offset;
		$current = $this->data[$this->offset];
		if ($current === 'i') {
			$this->offset++;
			$end = strpos($this->data, 'e', $this->offset);
			if ($end === false) {
				throw new InvalidArgumentException('Torrent contains an unterminated bencoded integer');
			}
			$digits = substr($this->data, $this->offset, $end - $this->offset);
			if (!preg_match('/^(?:0|-[1-9][0-9]*|[1-9][0-9]*)$/D', $digits) || strlen(ltrim($digits, '-')) > 18) {
				throw new InvalidArgumentException('Torrent contains a non-canonical or oversized integer');
			}
			$value = (int)$digits;
			if ((string)$value !== $digits) {
				throw new InvalidArgumentException('Torrent integer is outside the supported range');
			}
			$this->offset = $end + 1;
			return new TorrentBencodeNode('integer', $value, $start, $this->offset);
		}
		if ($current === 'l' || $current === 'd') {
			$this->offset++;
			$kind = $current === 'l' ? 'list' : 'dictionary';
			$values = [];
			while ($this->offset < $this->length && $this->data[$this->offset] !== 'e') {
				if ($kind === 'list') {
					$values[] = $this->decodeValue($depth + 1);
					continue;
				}
				$keyNode = $this->decodeValue($depth + 1);
				if ($keyNode->type !== 'string') {
					throw new InvalidArgumentException('Torrent dictionary keys must be byte strings');
				}
				$key = $keyNode->value;
				// Some older torrent creators emit unsorted keys. qBittorrent hashes the raw bytes and
				// accepts them; aria2 is refused separately (see "canonical"). Duplicates are ambiguous.
				if (array_key_exists($key, $values)) {
					throw new InvalidArgumentException('Torrent dictionary keys must be unique');
				}
				$values[$key] = $this->decodeValue($depth + 1);
			}
			if ($this->offset >= $this->length || $this->data[$this->offset] !== 'e') {
				throw new InvalidArgumentException('Torrent contains an unterminated bencoded container');
			}
			$this->offset++;
			return new TorrentBencodeNode($kind, $values, $start, $this->offset);
		}
		if ($current >= '0' && $current <= '9') {
			$colon = strpos($this->data, ':', $this->offset);
			if ($colon === false) {
				throw new InvalidArgumentException('Torrent contains an invalid bencoded string');
			}
			$digits = substr($this->data, $this->offset, $colon - $this->offset);
			if (!preg_match('/^(?:0|[1-9][0-9]*)$/D', $digits) || strlen($digits) > 8) {
				throw new InvalidArgumentException('Torrent contains a non-canonical string length');
			}
			$stringLength = (int)$digits;
			$stringStart = $colon + 1;
			if ($stringLength > $this->length - $stringStart) {
				throw new InvalidArgumentException('Torrent contains a truncated bencoded string');
			}
			$this->offset = $stringStart + $stringLength;
			return new TorrentBencodeNode('string', substr($this->data, $stringStart, $stringLength), $start, $this->offset);
		}
		throw new InvalidArgumentException('Torrent contains an invalid bencode token');
	}
}
