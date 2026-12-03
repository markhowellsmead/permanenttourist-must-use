<?php

namespace PT\MustUse\CLI;

use PT\MustUse\Package\Flickr;
use WP_CLI;
use WP_CLI\Utils;

/**
 * List and convert [pt_flickr] shortcodes.
 *
 * Only shortcodes which sit in a block of their own are converted. Shortcodes
 * in posts without any blocks yet, tag lists and shortcodes with an invalid
 * image ID are always skipped.
 */
class FlickrShortcodes
{
	private const STATUSES = ['ready', 'classic', 'not_standalone', 'tags', 'invalid'];

	private const STATUS_LABELS = [
		'ready' => 'ready to convert',
		'classic' => 'post has no blocks yet',
		'not_standalone' => 'not in a block of its own',
		'tags' => 'tag list',
		'invalid' => 'invalid image ID',
	];

	private $flickr;

	public function __construct(Flickr $flickr)
	{
		$this->flickr = $flickr;
	}

	/**
	 * Lists the [pt_flickr] shortcodes and whether each can be converted.
	 *
	 * ## OPTIONS
	 *
	 * [<post-id>...]
	 * : Only list the shortcodes in these posts.
	 *
	 * [--status=<status>]
	 * : Only list shortcodes with this status.
	 * ---
	 * options:
	 *   - ready
	 *   - classic
	 *   - not_standalone
	 *   - tags
	 *   - invalid
	 * ---
	 *
	 * [--format=<format>]
	 * : How to show the list.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp mhm flickr list
	 *     wp mhm flickr list --status=ready --format=count
	 *     wp mhm flickr list 254 1033
	 *
	 * @subcommand list
	 */
	public function list_($args, $assoc_args)
	{
		$rows = $this->rows($args, $assoc_args['status'] ?? null);
		$format = $assoc_args['format'] ?? 'table';

		if ($format === 'count') {
			WP_CLI::line((string) count($rows));
			return;
		}

		$items = array_map(fn($row) => [
			'post_id' => $row['post']->ID,
			'post_title' => $row['post']->post_title,
			'post_status' => $row['post']->post_status,
			'status' => $row['status'],
			'shortcode' => $row['shortcode'],
		], $rows);

		Utils\format_items($format, $items, ['post_id', 'post_title', 'post_status', 'status', 'shortcode']);

		if ($format === 'table') {
			$this->summary($rows);
		}
	}

	/**
	 * Replaces the [pt_flickr] shortcodes which are ready with image blocks.
	 *
	 * Each image is added to the media library unless it's already there.
	 * Shortcodes which can't be converted are skipped.
	 *
	 * ## OPTIONS
	 *
	 * [<post-id>...]
	 * : Only convert the shortcodes in these posts.
	 *
	 * [--dry-run]
	 * : Check each shortcode and show what would be done, without changing anything.
	 *
	 * [--limit=<number>]
	 * : Stop after this many shortcodes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mhm flickr convert --dry-run
	 *     wp mhm flickr convert --limit=10
	 *     wp mhm flickr convert 254
	 */
	public function convert($args, $assoc_args)
	{
		$dry_run = (bool) Utils\get_flag_value($assoc_args, 'dry-run', false);
		$limit = isset($assoc_args['limit']) ? (int) $assoc_args['limit'] : 0;

		if (isset($assoc_args['limit']) && $limit < 1) {
			WP_CLI::error('--limit must be a number above 0.');
		}

		$all_rows = $this->rows($args);
		$rows = array_values(array_filter($all_rows, fn($row) => $row['status'] === 'ready'));

		$this->summary($all_rows);

		if ($limit) {
			$rows = array_slice($rows, 0, $limit);
		}

		if (!$rows) {
			WP_CLI::success('There are no shortcodes to convert.');
			return;
		}

		if ($dry_run) {
			WP_CLI::line('Dry run: nothing will be changed.');
		}

		$done = 0;
		$failed = 0;
		$created = 0;

		foreach ($rows as $index => $row) {
			$post = $row['post'];
			$prefix = sprintf('[%d/%d] Post %d “%s”: %s', $index + 1, count($rows), $post->ID, $post->post_title, $row['shortcode']);
			$result = $this->flickr->convertShortcode($post->ID, $row['atts'], $dry_run);

			if (is_wp_error($result)) {
				$failed++;
				WP_CLI::warning("{$prefix}\n    {$result->get_error_message()}");
				continue;
			}

			$done++;
			$created += $result['attachment_created'] ? 1 : 0;

			$media = $result['attachment_created']
				? ($dry_run ? 'would add a new media library entry' : "added media library entry {$result['attachment_id']}")
				: ($dry_run ? "would use media library entry {$result['attachment_id']}" : "used media library entry {$result['attachment_id']}");
			$details = array_filter([
				$media,
				$result['align'] ? "align {$result['align']}" . (in_array($result['align'], ['left', 'right'], true) ? ' (in a group)' : '') : '',
				$result['caption'] !== '' ? "caption “{$result['caption']}”" : '',
			]);

			WP_CLI::line("{$prefix}\n    " . ($dry_run ? 'Would convert' : 'Converted') . ': ' . implode(', ', $details) . "\n    File: {$result['file_path']}");

			// Don't let the object cache grow without limit on long runs.
			if (!$dry_run && $index % 20 === 19) {
				wp_cache_flush_runtime();
			}
		}

		$message = $dry_run
			? sprintf('%d shortcodes would be converted, adding %d new media library entries. %d would fail.', $done, $created, $failed)
			: sprintf('%d shortcodes converted, adding %d new media library entries. %d failed.', $done, $created, $failed);

		if ($failed && !$done) {
			WP_CLI::error($message);
		}

		$failed ? WP_CLI::warning($message) : WP_CLI::success($message);
	}

	private function rows(array $post_ids, $status = null)
	{
		foreach ($post_ids as $post_id) {
			if (!ctype_digit((string) $post_id)) {
				WP_CLI::error("“{$post_id}” is not a post ID.");
			}
		}

		if ($status !== null && !in_array($status, self::STATUSES, true)) {
			WP_CLI::error("Unknown status “{$status}”.");
		}

		// WP-CLI runs without a logged-in user, so don't check capabilities.
		$rows = $this->flickr->findShortcodes(array_map('intval', $post_ids), false);

		if ($status !== null) {
			$rows = array_values(array_filter($rows, fn($row) => $row['status'] === $status));
		}

		return $rows;
	}

	private function summary(array $rows)
	{
		$counts = array_count_values(array_column($rows, 'status'));
		$parts = [];

		foreach (self::STATUS_LABELS as $status => $label) {
			if (!empty($counts[$status])) {
				$parts[] = "{$counts[$status]} {$label}";
			}
		}

		WP_CLI::line(sprintf('%d shortcodes found%s', count($rows), $parts ? ': ' . implode(', ', $parts) . '.' : '.'));
	}
}
