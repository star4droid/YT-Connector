<?php
/**
 * Tool catalog shared by the MCP server (for Claude) and the dashboard API.
 * Each tool: name, title, description, schema, access ('none'|'read'|'full'), readOnly, destructive, run(args, ctx).
 */
declare(strict_types=1);

function S_str(string $desc, array $extra = []): array { return ['type' => 'string', 'description' => $desc] + $extra; }
function S_int(string $desc, array $extra = []): array { return ['type' => 'integer', 'description' => $desc] + $extra; }
function S_bool(string $desc): array { return ['type' => 'boolean', 'description' => $desc]; }
function S_arr(string $desc, array $items = ['type' => 'string']): array { return ['type' => 'array', 'description' => $desc, 'items' => $items]; }
function S_obj(array $props, array $required = []): array
{
    $o = ['type' => 'object', 'properties' => (object)$props];
    if ($required) $o['required'] = $required;
    return $o;
}

const CH_ARG_DESC = 'Channel to act on: internal id, YouTube channel id (UC…), @handle or title. Optional when only one channel exists.';

/** Throws when the AI is not allowed this level of access to a channel. */
function access_check(array $ch, string $need, array $ctx): void
{
    if (!empty($ctx['admin'])) return;
    $have = $ch['ai_access'] ?: 'full';
    $rank = ['none' => 0, 'read' => 1, 'full' => 2];
    if (($rank[$have] ?? 0) < ($rank[$need] ?? 2)) {
        $msg = $have === 'none'
            ? 'AI access to channel "' . $ch['title'] . '" is disabled by the owner.'
            : 'Channel "' . $ch['title'] . '" is read-only for AI. Ask the owner to grant full control in the dashboard (Channels → AI access).';
        throw new UserError($msg);
    }
}

function tool_channel(array $a, string $need, array $ctx): array
{
    $ch = channel_resolve($a['channel'] ?? null);
    access_check($ch, $need, $ctx);
    return $ch;
}

function tools_catalog(): array
{
    static $tools = null;
    if ($tools !== null) return $tools;
    $ch = ['channel' => S_str(CH_ARG_DESC)];
    $videoArg = ['video_id' => S_str('YouTube video id (11 chars) or a youtube.com / youtu.be URL.')];

    $tools = [
        /* ---------- channels ---------- */
        [
            'name' => 'list_channels', 'title' => 'List channels', 'access' => 'none', 'readOnly' => true,
            'description' => 'Lists every YouTube channel connected to this site with cached stats and the AI access level (none / read / full). Start here.',
            'schema' => S_obj([]),
            'run' => function ($a, $ctx) {
                $rows = db_all('SELECT * FROM channels ORDER BY id');
                if (empty($ctx['admin'])) $rows = array_values(array_filter($rows, fn($r) => $r['ai_access'] !== 'none'));
                return ['channels' => array_map('channel_public', $rows), 'count' => count($rows)];
            },
        ],
        [
            'name' => 'get_channel', 'title' => 'Get channel details', 'access' => 'read', 'readOnly' => true,
            'description' => 'Fetches live channel details from YouTube: title, description, keywords, statistics, branding, country, and refreshes cached stats.',
            'schema' => S_obj($ch),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $yt = new YouTube($c);
                $info = $yt->syncChannel();
                return [
                    'channel' => channel_public($yt->ch),
                    'youtube' => [
                        'id' => $info['id'],
                        'title' => $info['snippet']['title'] ?? '',
                        'description' => $info['snippet']['description'] ?? '',
                        'custom_url' => $info['snippet']['customUrl'] ?? null,
                        'published_at' => $info['snippet']['publishedAt'] ?? null,
                        'country' => $info['snippet']['country'] ?? null,
                        'keywords' => $info['brandingSettings']['channel']['keywords'] ?? '',
                        'default_language' => $info['brandingSettings']['channel']['defaultLanguage'] ?? null,
                        'statistics' => $info['statistics'] ?? [],
                        'topics' => $info['topicDetails']['topicCategories'] ?? [],
                        'made_for_kids' => $info['status']['madeForKids'] ?? null,
                        'url' => 'https://www.youtube.com/channel/' . $info['id'],
                    ],
                ];
            },
        ],
        [
            'name' => 'update_channel', 'title' => 'Update channel branding', 'access' => 'full', 'readOnly' => false,
            'description' => 'Updates the channel description, keywords (space separated, quote multi-word), country (ISO code), default language, or unsubscribed trailer video id.',
            'schema' => S_obj($ch + [
                'description' => S_str('New channel description (max 1000 chars).'),
                'keywords' => S_str('Channel keywords, space separated. Wrap multi-word keywords in double quotes.'),
                'country' => S_str('ISO 3166-1 alpha-2 country code, e.g. US, SA, SD.'),
                'default_language' => S_str('BCP-47 language code, e.g. en, ar.'),
                'unsubscribed_trailer' => S_str('Video id shown as trailer to non-subscribers.'),
            ]),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $yt = new YouTube($c);
                $yt->updateBranding([
                    'description' => $a['description'] ?? null,
                    'keywords' => $a['keywords'] ?? null,
                    'country' => $a['country'] ?? null,
                    'defaultLanguage' => $a['default_language'] ?? null,
                    'unsubscribedTrailer' => $a['unsubscribed_trailer'] ?? null,
                ]);
                return ['ok' => true, 'message' => 'Channel branding updated.'];
            },
        ],

        /* ---------- videos ---------- */
        [
            'name' => 'list_videos', 'title' => 'List channel videos', 'access' => 'read', 'readOnly' => true,
            'description' => 'Lists the channel\'s uploaded videos (public, unlisted, private and scheduled) newest first with views, likes, comments, duration, privacy and tags. Use page_token for more. Use query to search the channel (costs more quota).',
            'schema' => S_obj($ch + [
                'max_results' => S_int('1-50, default 25.'),
                'page_token' => S_str('Token from a previous call to get the next page.'),
                'query' => S_str('Optional search text within this channel\'s videos.'),
                'order' => S_str('With query only: date | viewCount | rating | title | relevance.'),
            ]),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                return (new YouTube($c))->listVideos((int)($a['max_results'] ?? 25), $a['page_token'] ?? null, $a['query'] ?? null, $a['order'] ?? 'date');
            },
        ],
        [
            'name' => 'get_video', 'title' => 'Get video details', 'access' => 'read', 'readOnly' => true,
            'description' => 'Full details of one video: title, full description, tags, category, privacy, schedule, duration, definition, captions flag, stats, topics, processing status, file details and YouTube improvement suggestions (owner only). Works on any public video id too, for competitor research.',
            'schema' => S_obj($ch + $videoArg, ['video_id']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $v = (new YouTube($c))->getVideo(video_id_from($a['video_id'] ?? ''));
                $v['url'] = 'https://youtu.be/' . $v['id'];
                $v['studio_url'] = 'https://studio.youtube.com/video/' . $v['id'] . '/edit';
                $v['duration_seconds'] = iso8601_duration_seconds($v['contentDetails']['duration'] ?? null);
                return $v;
            },
        ],
        [
            'name' => 'get_video_visuals', 'title' => 'See video thumbnail & frames', 'access' => 'read', 'readOnly' => true,
            'description' => 'Returns the current thumbnail plus 3 auto-captured frames from the start, middle and end of the video as images, so you can visually analyse the content and judge the thumbnail.',
            'schema' => S_obj($ch + $videoArg + ['include_frames' => S_bool('Also return the 3 auto frames (default true).')], ['video_id']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $id = video_id_from($a['video_id'] ?? '');
                $v = (new YouTube($c))->getVideo($id, false);
                $th = $v['snippet']['thumbnails'] ?? [];
                $main = $th['maxres']['url'] ?? $th['standard']['url'] ?? $th['high']['url'] ?? ('https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg');
                $urls = ['Current thumbnail' => $main];
                if (($a['include_frames'] ?? true) !== false) {
                    foreach ([1 => 'Frame ~25%', 2 => 'Frame ~50%', 3 => 'Frame ~75%'] as $n => $label) {
                        $urls[$label] = 'https://i.ytimg.com/vi/' . $id . '/hq' . $n . '.jpg';
                    }
                }
                $content = [['type' => 'text', 'text' => 'Video: ' . ($v['snippet']['title'] ?? $id) . ' (' . $id . ')']];
                foreach ($urls as $label => $u) {
                    try {
                        $r = http_request('GET', $u, ['timeout' => 20]);
                        if ($r['status'] === 200 && strlen($r['body']) > 1500) {
                            $content[] = ['type' => 'text', 'text' => $label . ':'];
                            $content[] = ['type' => 'image', 'data' => base64_encode($r['body']), 'mimeType' => YouTube::sniffImage($r['body']) ?: 'image/jpeg'];
                        }
                    } catch (Throwable $e) { /* skip unavailable frame */ }
                }
                return ['__content' => $content];
            },
        ],
        [
            'name' => 'update_video', 'title' => 'Edit video metadata', 'access' => 'full', 'readOnly' => false,
            'description' => 'Edits a video. Only the fields you pass change; everything else is kept. Supports title, description, tags (replace) or add_tags/remove_tags, category, privacy (public|unlisted|private), publish_at (schedule — ISO date-time, sets privacy to private until then; pass empty string to clear), made_for_kids, default language, embeddable, license, public stats, synthetic-media disclosure, recording date.',
            'schema' => S_obj($ch + $videoArg + [
                'title' => S_str('Max 100 characters.'),
                'description' => S_str('Max 5000 characters.'),
                'tags' => S_arr('Replaces all tags (total ≤ 500 chars).'),
                'add_tags' => S_arr('Tags to add, keeping existing ones.'),
                'remove_tags' => S_arr('Tags to remove.'),
                'category_id' => S_str('Category id, see list_categories (e.g. 22 People & Blogs, 20 Gaming, 27 Education, 28 Science & Tech).'),
                'privacy' => S_str('public | unlisted | private', ['enum' => ['public', 'unlisted', 'private']]),
                'publish_at' => S_str('Schedule publish time, ISO 8601 e.g. 2026-12-01T18:00:00+03:00. Empty string removes the schedule.'),
                'made_for_kids' => S_bool('Self-declared made for kids.'),
                'default_language' => S_str('Language of title/description, e.g. ar, en.'),
                'default_audio_language' => S_str('Spoken language of the video.'),
                'embeddable' => S_bool('Allow embedding.'),
                'license' => S_str('youtube | creativeCommon', ['enum' => ['youtube', 'creativeCommon']]),
                'public_stats_viewable' => S_bool('Show like counts publicly.'),
                'contains_synthetic_media' => S_bool('Disclose altered or synthetic (AI) content.'),
                'recording_date' => S_str('Recording date, ISO 8601.'),
            ], ['video_id']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $yt = new YouTube($c);
                $id = video_id_from($a['video_id'] ?? '');
                $res = $yt->updateVideo($id, $a);
                return ['ok' => true, 'video' => $yt->compactVideo($res + ['statistics' => [], 'contentDetails' => []])];
            },
        ],
        [
            'name' => 'set_thumbnail', 'title' => 'Set custom thumbnail', 'access' => 'full', 'readOnly' => false,
            'description' => 'Replaces the video thumbnail. Provide image_url (public JPEG/PNG link) or image_base64 (raw base64 or data URI). Recommended 1280×720, ≤ 2 MB. The channel must be verified to use custom thumbnails.',
            'schema' => S_obj($ch + $videoArg + [
                'image_url' => S_str('Public URL of a JPEG/PNG image.'),
                'image_base64' => S_str('Base64 image data (or data:image/png;base64,… URI).'),
            ], ['video_id']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $id = video_id_from($a['video_id'] ?? '');
                if (!empty($a['image_base64'])) {
                    $bytes = base64_decode(preg_replace('#^data:[^,]+,#', '', (string)$a['image_base64']), true);
                    if ($bytes === false) throw new UserError('image_base64 is not valid base64.');
                } elseif (!empty($a['image_url'])) {
                    $bytes = fetch_image_bytes((string)$a['image_url']);
                } else {
                    throw new UserError('Pass image_url or image_base64.');
                }
                $r = (new YouTube($c))->setThumbnail($id, $bytes);
                return ['ok' => true, 'thumbnails' => $r['items'][0] ?? $r];
            },
        ],
        [
            'name' => 'delete_video', 'title' => 'Delete video', 'access' => 'full', 'readOnly' => false, 'destructive' => true,
            'description' => 'Permanently deletes a video from YouTube. Irreversible — confirm with the user first and pass confirm=true.',
            'schema' => S_obj($ch + $videoArg + ['confirm' => S_bool('Must be true.')], ['video_id', 'confirm']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                if (($a['confirm'] ?? false) !== true) throw new UserError('Set confirm=true after the user explicitly approved deleting this video.');
                $id = video_id_from($a['video_id'] ?? '');
                (new YouTube($c))->deleteVideo($id);
                return ['ok' => true, 'deleted' => $id];
            },
        ],

        /* ---------- uploads ---------- */
        [
            'name' => 'create_upload_link', 'title' => 'Create upload link', 'access' => 'full', 'readOnly' => false,
            'description' => 'Creates a one-time web page where the user can drop a video file from their device (valid 48h). Give the link to the user; after they upload, call upload_video with the returned upload_id and the metadata (or pass the metadata now so it publishes automatically).',
            'schema' => S_obj($ch + [
                'title' => S_str('Optional: video title. If given (with other fields) the video is published automatically after the file arrives.'),
                'description' => S_str('Optional description.'),
                'tags' => S_arr('Optional tags.'),
                'privacy' => S_str('private | unlisted | public (default private).'),
                'publish_at' => S_str('Optional schedule (ISO 8601).'),
                'category_id' => S_str('Optional category id.'),
                'made_for_kids' => S_bool('Default false.'),
            ]),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $meta = upload_meta_from($a);
                if (empty($meta['title'])) $meta['await_metadata'] = true;
                $u = upload_create((int)$c['id'], 'link', $meta);
                $p = upload_public($u);
                $p['instructions'] = 'Send this link to the user: ' . $p['upload_page'] . ' . When they finish, call upload_status (or upload_video with upload_id and metadata if no title was set).';
                return $p;
            },
        ],
        [
            'name' => 'upload_video', 'title' => 'Upload / publish video', 'access' => 'full', 'readOnly' => false,
            'description' => 'Uploads a video to YouTube. Source is either source_url (a direct, publicly downloadable video file link) or upload_id (a file the user dropped via create_upload_link or the dashboard). The transfer runs in the background in chunks; this call works for ~25s and returns progress. Call upload_status until status is "done". Optional thumbnail and playlist are applied when finished.',
            'schema' => S_obj($ch + [
                'source_url' => S_str('Direct link to the video file (mp4, mov, webm…).'),
                'upload_id' => S_int('Id from create_upload_link / dashboard staging.'),
                'title' => S_str('Max 100 characters.'),
                'description' => S_str('Max 5000 characters.'),
                'tags' => S_arr('Tags.'),
                'category_id' => S_str('Default 22.'),
                'privacy' => S_str('private | unlisted | public (default private).', ['enum' => ['private', 'unlisted', 'public']]),
                'publish_at' => S_str('Schedule (ISO 8601). Forces private until then.'),
                'made_for_kids' => S_bool('Default false.'),
                'default_language' => S_str('e.g. ar, en.'),
                'notify_subscribers' => S_bool('Default true.'),
                'contains_synthetic_media' => S_bool('Disclose AI-generated/altered content.'),
                'thumbnail_url' => S_str('Optional thumbnail image URL to set after upload.'),
                'playlist_id' => S_str('Optional playlist to add the video to.'),
            ], ['title']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $meta = upload_meta_from($a);
                if (!empty($a['upload_id'])) {
                    $u = upload_get((int)$a['upload_id']);
                    if (!$u || (int)$u['channel_id'] !== (int)$c['id']) throw new UserError('upload_id not found for this channel.');
                    if ($u['status'] === 'waiting_file') throw new UserError('The user has not uploaded the file yet. Ask them to open: ' . base_url() . '/drop.php?t=' . $u['token']);
                    $old = json_decode($u['meta'] ?: '{}', true) ?: [];
                    unset($old['await_metadata']);
                    upload_set((int)$u['id'], ['meta' => json_encode(array_merge($old, $meta), JSON_UNESCAPED_UNICODE)]);
                    return upload_step((int)$u['id'], 25);
                }
                if (empty($a['source_url'])) throw new UserError('Pass source_url or upload_id. To get a file from the user, call create_upload_link first.');
                if (!preg_match('#^https?://#i', (string)$a['source_url'])) throw new UserError('source_url must be http(s).');
                $u = upload_create((int)$c['id'], 'url', $meta, ['source_url' => $a['source_url'], 'filename' => basename(parse_url((string)$a['source_url'], PHP_URL_PATH) ?: 'video')]);
                return upload_step((int)$u['id'], 25);
            },
        ],
        [
            'name' => 'upload_status', 'title' => 'Upload progress', 'access' => 'read', 'readOnly' => false,
            'description' => 'Checks an upload job and pushes it forward for up to ~25 seconds. Call repeatedly until status is "done" (then video_id is set) or "error". Without upload_id lists recent uploads.',
            'schema' => S_obj(['upload_id' => S_int('Upload job id.'), 'continue' => S_bool('Push more data now (default true).')]),
            'run' => function ($a, $ctx) {
                if (empty($a['upload_id'])) {
                    return ['uploads' => array_map('upload_public', db_all('SELECT * FROM uploads ORDER BY id DESC LIMIT 15'))];
                }
                $u = upload_get((int)$a['upload_id']);
                if (!$u) throw new UserError('Upload not found');
                if ((int)$u['channel_id'] > 0) access_check(channel_get((int)$u['channel_id']) ?? ['ai_access' => 'none', 'title' => '?'], 'read', $ctx);
                if (($a['continue'] ?? true) && in_array($u['status'], ['downloading', 'ready', 'uploading'], true)) {
                    return upload_step((int)$u['id'], 25);
                }
                return upload_public($u);
            },
        ],

        [
            'name' => 'upload_file_start', 'title' => 'Upload a video file directly', 'access' => 'full', 'readOnly' => false,
            'description' => 'Uploads a video file that YOU have (e.g. in your sandbox / attached to the chat) with no public link needed. The file is staged on the server, sent to YouTube, then deleted from the server immediately. Step 1: call this with filename, size (bytes) and the video metadata. It returns upload_id and a one-time put_url. Step 2 (preferred, any size): send the raw bytes from your sandbox: curl -X PUT --data-binary @file "<put_url>&offset=0" (in chunks with offset for large files). Step 2 (alternative, small files only): call upload_file_chunk with base64 pieces, or pass the whole file as data_base64 here. When all bytes arrive the YouTube upload starts automatically; poll upload_status until "done".',
            'schema' => S_obj($ch + [
                'filename' => S_str('File name, e.g. clip.mp4.'),
                'size' => S_int('Exact file size in bytes.'),
                'mime' => S_str('MIME type, default video/mp4.'),
                'data_base64' => S_str('Optional: the whole file as base64 (only for small files).'),
                'title' => S_str('Max 100 characters.'),
                'description' => S_str('Max 5000 characters.'),
                'tags' => S_arr('Tags.'),
                'category_id' => S_str('Default 22.'),
                'privacy' => S_str('private | unlisted | public (default private).', ['enum' => ['private', 'unlisted', 'public']]),
                'publish_at' => S_str('Schedule (ISO 8601).'),
                'made_for_kids' => S_bool('Default false.'),
                'default_language' => S_str('e.g. ar, en.'),
                'notify_subscribers' => S_bool('Default true.'),
                'contains_synthetic_media' => S_bool('Disclose AI-generated/altered content.'),
                'thumbnail_url' => S_str('Optional thumbnail URL.'),
                'thumbnail_base64' => S_str('Optional thumbnail as base64 (JPEG/PNG ≤ 2 MB).'),
                'playlist_id' => S_str('Optional playlist to add the video to.'),
            ], ['size', 'title']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $size = (int)($a['size'] ?? 0);
                if ($size <= 0) throw new UserError('size (bytes) is required.');
                $u = upload_create((int)$c['id'], 'mcp', upload_meta_from($a), [
                    'filename' => mb_substr((string)($a['filename'] ?? 'video.mp4'), 0, 200),
                    'size' => $size,
                    'mime' => (string)($a['mime'] ?? 'video/mp4'),
                    'expires' => time() + 6 * 3600,
                ]);
                if (!empty($a['data_base64'])) {
                    $u = upload_append_base64($u, 0, (string)$a['data_base64']);
                    if ($u['status'] === 'ready') return upload_step((int)$u['id'], 25);
                }
                $put = base_url() . '/upload.php?t=' . $u['token'];
                return upload_public($u) + [
                    'put_url' => $put,
                    'chunk_hint' => 'PUT raw bytes, 8–50 MB per request, offset = bytes already received.',
                    'curl_single' => 'curl -sS -X PUT --data-binary @"FILE" "' . $put . '&offset=0"',
                    'curl_chunked' => 'split -b 20M -d FILE part_ && o=0; for p in part_*; do curl -sS -X PUT --data-binary @"$p" "' . $put . '&offset=$o"; o=$((o+$(stat -c%s "$p"))); done',
                    'next' => 'After the bytes are sent the YouTube upload starts; call upload_status with upload_id until status is "done". The staged file is deleted right after.',
                ];
            },
        ],
        [
            'name' => 'upload_file_chunk', 'title' => 'Send file chunk (base64)', 'access' => 'full', 'readOnly' => false,
            'description' => 'Sends the next piece of a file started with upload_file_start, as base64. offset must equal the bytes already received (returned as "received"). Keep each chunk ≤ ~4 MB of raw data. When the last chunk arrives the YouTube upload begins automatically.',
            'schema' => S_obj([
                'upload_id' => S_int('From upload_file_start.'),
                'offset' => S_int('Byte offset of this chunk.'),
                'data_base64' => S_str('Chunk content in base64.'),
            ], ['upload_id', 'offset', 'data_base64']),
            'run' => function ($a, $ctx) {
                $u = upload_get((int)($a['upload_id'] ?? 0));
                if (!$u || $u['source'] !== 'mcp') throw new UserError('Upload not found (start with upload_file_start).');
                access_check(channel_get((int)$u['channel_id']) ?? ['ai_access' => 'none', 'title' => '?'], 'full', $ctx);
                $u = upload_append_base64($u, (int)($a['offset'] ?? 0), (string)($a['data_base64'] ?? ''));
                if ($u['status'] === 'ready') return upload_step((int)$u['id'], 20);
                return upload_public($u);
            },
        ],
        [
            'name' => 'upload_cancel', 'title' => 'Cancel upload', 'access' => 'full', 'readOnly' => false,
            'description' => 'Cancels an unfinished upload job and deletes its staged file from the server.',
            'schema' => S_obj(['upload_id' => S_int('Upload id.')], ['upload_id']),
            'run' => function ($a, $ctx) {
                $u = upload_get((int)($a['upload_id'] ?? 0));
                if (!$u) throw new UserError('Upload not found');
                if ((int)$u['channel_id'] > 0) access_check(channel_get((int)$u['channel_id']) ?? ['ai_access' => 'none', 'title' => '?'], 'full', $ctx);
                upload_discard($u, 'cancelled');
                return ['ok' => true, 'cancelled' => (int)$u['id']];
            },
        ],

        /* ---------- playlists ---------- */
        [
            'name' => 'list_playlists', 'title' => 'List playlists', 'access' => 'read', 'readOnly' => true,
            'description' => 'Lists the channel\'s playlists, or the videos inside one playlist when playlist_id is given.',
            'schema' => S_obj($ch + ['playlist_id' => S_str('If set, list items of this playlist.'), 'page_token' => S_str('Next page token.')]),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $yt = new YouTube($c);
                if (!empty($a['playlist_id'])) return $yt->playlistItems((string)$a['playlist_id'], 50, $a['page_token'] ?? null);
                return $yt->listPlaylists(50, $a['page_token'] ?? null);
            },
        ],
        [
            'name' => 'manage_playlist', 'title' => 'Create / edit playlists', 'access' => 'full', 'readOnly' => false,
            'description' => 'Playlist actions: create (title, description, privacy), update (playlist_id + fields), delete (playlist_id, confirm), add_video (playlist_id, video_id, optional position), remove_item (item_id from list_playlists), move_item (item_id, playlist_id, video_id, position).',
            'schema' => S_obj($ch + [
                'action' => S_str('create | update | delete | add_video | remove_item | move_item', ['enum' => ['create', 'update', 'delete', 'add_video', 'remove_item', 'move_item']]),
                'playlist_id' => S_str('Playlist id.'),
                'title' => S_str('Playlist title.'),
                'description' => S_str('Playlist description.'),
                'privacy' => S_str('public | unlisted | private'),
                'video_id' => S_str('Video id for add_video / move_item.'),
                'item_id' => S_str('Playlist item id for remove_item / move_item.'),
                'position' => S_int('Zero-based position.'),
                'confirm' => S_bool('Required true for delete.'),
            ], ['action']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $yt = new YouTube($c);
                switch ($a['action'] ?? '') {
                    case 'create':
                        if (empty($a['title'])) throw new UserError('title required');
                        $r = $yt->api('POST', '/playlists', ['part' => 'snippet,status'], [
                            'snippet' => ['title' => $a['title'], 'description' => $a['description'] ?? ''],
                            'status' => ['privacyStatus' => $a['privacy'] ?? 'public'],
                        ]);
                        return ['ok' => true, 'playlist_id' => $r['id'] ?? null];
                    case 'update':
                        $cur = $yt->api('GET', '/playlists', ['part' => 'snippet,status', 'id' => $a['playlist_id'] ?? '']);
                        $p = $cur['items'][0] ?? null;
                        if (!$p) throw new UserError('Playlist not found');
                        $r = $yt->api('PUT', '/playlists', ['part' => 'snippet,status'], [
                            'id' => $p['id'],
                            'snippet' => ['title' => $a['title'] ?? $p['snippet']['title'], 'description' => $a['description'] ?? ($p['snippet']['description'] ?? '')],
                            'status' => ['privacyStatus' => $a['privacy'] ?? $p['status']['privacyStatus']],
                        ]);
                        return ['ok' => true, 'playlist_id' => $r['id'] ?? null];
                    case 'delete':
                        if (($a['confirm'] ?? false) !== true) throw new UserError('confirm=true is required to delete a playlist.');
                        $yt->request('DELETE', YT_API . '/playlists', ['id' => $a['playlist_id'] ?? '']);
                        return ['ok' => true];
                    case 'add_video':
                        $sn = ['playlistId' => $a['playlist_id'] ?? '', 'resourceId' => ['kind' => 'youtube#video', 'videoId' => video_id_from($a['video_id'] ?? '')]];
                        if (isset($a['position'])) $sn['position'] = (int)$a['position'];
                        $r = $yt->api('POST', '/playlistItems', ['part' => 'snippet'], ['snippet' => $sn]);
                        return ['ok' => true, 'item_id' => $r['id'] ?? null];
                    case 'remove_item':
                        $yt->request('DELETE', YT_API . '/playlistItems', ['id' => $a['item_id'] ?? '']);
                        return ['ok' => true];
                    case 'move_item':
                        $r = $yt->api('PUT', '/playlistItems', ['part' => 'snippet'], ['id' => $a['item_id'] ?? '', 'snippet' => [
                            'playlistId' => $a['playlist_id'] ?? '', 'position' => (int)($a['position'] ?? 0),
                            'resourceId' => ['kind' => 'youtube#video', 'videoId' => video_id_from($a['video_id'] ?? '')],
                        ]]);
                        return ['ok' => true];
                }
                throw new UserError('Unknown action');
            },
        ],

        /* ---------- comments ---------- */
        [
            'name' => 'list_comments', 'title' => 'Read comments', 'access' => 'read', 'readOnly' => true,
            'description' => 'Lists comment threads (with replies) on a video, or across the whole channel when video_id is omitted. Filter by search text or moderation status (published | heldForReview | likelySpam).',
            'schema' => S_obj($ch + [
                'video_id' => S_str('Optional video id.'),
                'max_results' => S_int('1-100, default 20.'),
                'page_token' => S_str('Next page.'),
                'search' => S_str('Only comments containing this text.'),
                'moderation_status' => S_str('published | heldForReview | likelySpam'),
                'order' => S_str('time | relevance'),
            ]),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $vid = !empty($a['video_id']) ? video_id_from($a['video_id']) : null;
                return (new YouTube($c))->listComments($vid, (int)($a['max_results'] ?? 20), $a['page_token'] ?? null, $a['search'] ?? null, $a['moderation_status'] ?? 'published', $a['order'] ?? 'time');
            },
        ],
        [
            'name' => 'manage_comment', 'title' => 'Reply / moderate comments', 'access' => 'full', 'readOnly' => false,
            'description' => 'Comment actions: reply (comment_id = top-level comment id, text), post (video_id, text — new top-level comment as the channel), edit (comment_id of your own comment, text), delete (comment_id), set_status (comment_id, status: published | heldForReview | rejected, optional ban_author).',
            'schema' => S_obj($ch + [
                'action' => S_str('reply | post | edit | delete | set_status', ['enum' => ['reply', 'post', 'edit', 'delete', 'set_status']]),
                'comment_id' => S_str('Comment id.'),
                'video_id' => S_str('Video id for post.'),
                'text' => S_str('Comment text.'),
                'status' => S_str('published | heldForReview | rejected'),
                'ban_author' => S_bool('With rejected: also ban the author.'),
            ], ['action']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $yt = new YouTube($c);
                switch ($a['action'] ?? '') {
                    case 'reply':
                        $r = $yt->api('POST', '/comments', ['part' => 'snippet'], ['snippet' => ['parentId' => $a['comment_id'] ?? '', 'textOriginal' => (string)($a['text'] ?? '')]]);
                        return ['ok' => true, 'comment_id' => $r['id'] ?? null];
                    case 'post':
                        $r = $yt->api('POST', '/commentThreads', ['part' => 'snippet'], ['snippet' => [
                            'videoId' => video_id_from($a['video_id'] ?? ''),
                            'topLevelComment' => ['snippet' => ['textOriginal' => (string)($a['text'] ?? '')]],
                        ]]);
                        return ['ok' => true, 'thread_id' => $r['id'] ?? null];
                    case 'edit':
                        $r = $yt->api('PUT', '/comments', ['part' => 'snippet'], ['id' => $a['comment_id'] ?? '', 'snippet' => ['textOriginal' => (string)($a['text'] ?? '')]]);
                        return ['ok' => true];
                    case 'delete':
                        $yt->request('DELETE', YT_API . '/comments', ['id' => $a['comment_id'] ?? '']);
                        return ['ok' => true];
                    case 'set_status':
                        $q = ['id' => $a['comment_id'] ?? '', 'moderationStatus' => $a['status'] ?? 'published'];
                        if (!empty($a['ban_author']) && ($a['status'] ?? '') === 'rejected') $q['banAuthor'] = 'true';
                        $yt->request('POST', YT_API . '/comments/setModerationStatus', $q);
                        return ['ok' => true];
                }
                throw new UserError('Unknown action');
            },
        ],

        /* ---------- captions ---------- */
        [
            'name' => 'list_captions', 'title' => 'List captions', 'access' => 'read', 'readOnly' => true,
            'description' => 'Lists caption/subtitle tracks of a video (including auto-generated "asr" tracks).',
            'schema' => S_obj($ch + $videoArg, ['video_id']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                return ['captions' => (new YouTube($c))->listCaptions(video_id_from($a['video_id'] ?? ''))];
            },
        ],
        [
            'name' => 'get_transcript', 'title' => 'Read transcript', 'access' => 'read', 'readOnly' => true,
            'description' => 'Downloads a caption track as text so you can analyse what is said in the video (summaries, chapters, SEO descriptions, hooks). Picks the best track automatically if caption_id is omitted (prefers language if given).',
            'schema' => S_obj($ch + $videoArg + [
                'caption_id' => S_str('Specific track id from list_captions.'),
                'language' => S_str('Preferred language code, e.g. ar.'),
                'format' => S_str('srt (with timestamps, default) | vtt | sbv | plain', ['enum' => ['srt', 'vtt', 'sbv', 'plain']]),
            ], ['video_id']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $yt = new YouTube($c);
                $vid = video_id_from($a['video_id'] ?? '');
                $capId = $a['caption_id'] ?? null;
                $chosen = null;
                if (!$capId) {
                    $list = $yt->listCaptions($vid);
                    if (!$list) throw new UserError('This video has no caption tracks yet.');
                    usort($list, function ($x, $y) use ($a) {
                        $lang = $a['language'] ?? '';
                        $sx = ($lang && stripos((string)$x['language'], $lang) === 0 ? 4 : 0) + ($x['is_auto'] ? 0 : 2);
                        $sy = ($lang && stripos((string)$y['language'], $lang) === 0 ? 4 : 0) + ($y['is_auto'] ? 0 : 2);
                        return $sy <=> $sx;
                    });
                    $chosen = $list[0];
                    $capId = $chosen['caption_id'];
                }
                $fmt = $a['format'] ?? 'srt';
                $text = $yt->downloadCaption($capId, $fmt === 'plain' ? 'srt' : $fmt);
                if ($fmt === 'plain') {
                    $text = preg_replace('/^\d+\s*$/m', '', $text);
                    $text = preg_replace('/^\d\d:\d\d:\d\d[,.]\d+ --> .*$/m', '', $text);
                    $text = trim(preg_replace("/\n{2,}/", "\n", $text));
                }
                return ['caption' => $chosen ?? ['caption_id' => $capId], 'format' => $fmt, 'length' => mb_strlen($text), 'text' => mb_substr($text, 0, 200000)];
            },
        ],
        [
            'name' => 'manage_caption', 'title' => 'Upload / delete captions', 'access' => 'full', 'readOnly' => false,
            'description' => 'upload: adds a caption track (content in SRT or WebVTT, language code, name). delete: removes a track (caption_id). Great for translated subtitles you write.',
            'schema' => S_obj($ch + [
                'action' => S_str('upload | delete', ['enum' => ['upload', 'delete']]),
                'video_id' => S_str('Video id (upload).'),
                'caption_id' => S_str('Track id (delete).'),
                'language' => S_str('Language code, e.g. ar, en.'),
                'name' => S_str('Track name shown to viewers (can be empty).'),
                'content' => S_str('SRT or VTT text.'),
                'draft' => S_bool('Upload as draft (hidden).'),
            ], ['action']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'full', $ctx);
                $yt = new YouTube($c);
                if (($a['action'] ?? '') === 'delete') {
                    $yt->request('DELETE', YT_API . '/captions', ['id' => $a['caption_id'] ?? '']);
                    return ['ok' => true];
                }
                if (empty($a['content']) || empty($a['language'])) throw new UserError('content and language are required');
                $r = $yt->uploadCaption(video_id_from($a['video_id'] ?? ''), (string)$a['language'], (string)($a['name'] ?? ''), (string)$a['content'], !empty($a['draft']));
                return ['ok' => true, 'caption_id' => $r['id'] ?? null];
            },
        ],

        /* ---------- analytics ---------- */
        [
            'name' => 'analytics_summary', 'title' => 'Analytics summary', 'access' => 'read', 'readOnly' => true,
            'description' => 'Ready-made analytics for the channel (or one video): totals vs previous period (views, watch minutes, avg view duration/percentage, subs gained/lost, likes, comments, shares), daily series, traffic sources, top countries, devices, age/gender, top videos — or audience retention curve for a video. Data lags ~2 days.',
            'schema' => S_obj($ch + [
                'days' => S_int('Period length in days: 7, 28, 90, 365… (default 28).'),
                'video_id' => S_str('Optional: analyse a single video.'),
            ]),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $vid = !empty($a['video_id']) ? video_id_from($a['video_id']) : null;
                return analytics_summary(new YouTube($c), (int)($a['days'] ?? 28), $vid);
            },
        ],
        [
            'name' => 'query_analytics', 'title' => 'Custom analytics query', 'access' => 'read', 'readOnly' => true,
            'description' => 'Raw YouTube Analytics API v2 report for advanced questions. Examples — metrics: views,estimatedMinutesWatched,averageViewDuration,subscribersGained,likes,shares,cardClickRate,annotationClickThroughRate,estimatedRevenue (monetized channels); dimensions: day,month,video,country,deviceType,insightTrafficSourceType,insightTrafficSourceDetail,ageGroup,gender,playbackLocationType,subscribedStatus,creatorContentType; filters: video==ID;country==US.',
            'schema' => S_obj($ch + [
                'start_date' => S_str('YYYY-MM-DD (default 28 days ago).'),
                'end_date' => S_str('YYYY-MM-DD (default yesterday).'),
                'metrics' => S_str('Comma separated metrics.'),
                'dimensions' => S_str('Comma separated dimensions.'),
                'filters' => S_str('e.g. video==abc123;country==SA'),
                'sort' => S_str('e.g. -views'),
                'max_results' => S_int('Row limit.'),
                'currency' => S_str('For revenue metrics, e.g. USD.'),
            ], ['metrics']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                return (new YouTube($c))->report([
                    'startDate' => $a['start_date'] ?? gmdate('Y-m-d', time() - 29 * 86400),
                    'endDate' => $a['end_date'] ?? gmdate('Y-m-d', time() - 86400),
                    'metrics' => $a['metrics'] ?? 'views',
                    'dimensions' => $a['dimensions'] ?? null,
                    'filters' => $a['filters'] ?? null,
                    'sort' => $a['sort'] ?? null,
                    'maxResults' => $a['max_results'] ?? null,
                    'currency' => $a['currency'] ?? null,
                ]);
            },
        ],
        [
            'name' => 'list_categories', 'title' => 'Video categories', 'access' => 'read', 'readOnly' => true,
            'description' => 'Lists assignable video category ids for a region.',
            'schema' => S_obj($ch + ['region' => S_str('ISO country code, default US.'), 'language' => S_str('Display language, default en.')]),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                return ['categories' => (new YouTube($c))->categories($a['region'] ?? 'US', $a['language'] ?? 'en')];
            },
        ],
        [
            'name' => 'search_youtube', 'title' => 'Search YouTube (research)', 'access' => 'read', 'readOnly' => true,
            'description' => 'Searches all of public YouTube for competitor / trend research. Returns videos with stats. Costs 100 quota units per call — use sparingly.',
            'schema' => S_obj($ch + [
                'query' => S_str('Search text.'),
                'max_results' => S_int('1-25, default 10.'),
                'order' => S_str('relevance | date | viewCount | rating'),
                'region' => S_str('ISO country code.'),
                'language' => S_str('Relevance language, e.g. ar.'),
                'published_after' => S_str('ISO date, e.g. 2026-01-01T00:00:00Z'),
                'duration' => S_str('any | short (<4m) | medium | long (>20m)'),
            ], ['query']),
            'run' => function ($a, $ctx) {
                $c = tool_channel($a, 'read', $ctx);
                $yt = new YouTube($c);
                $q = ['part' => 'id', 'type' => 'video', 'q' => $a['query'], 'maxResults' => max(1, min(25, (int)($a['max_results'] ?? 10))), 'order' => $a['order'] ?? 'relevance'];
                if (!empty($a['region'])) $q['regionCode'] = $a['region'];
                if (!empty($a['language'])) $q['relevanceLanguage'] = $a['language'];
                if (!empty($a['published_after'])) $q['publishedAfter'] = YouTube::isoTime($a['published_after']);
                if (!empty($a['duration'])) $q['videoDuration'] = $a['duration'];
                $d = $yt->api('GET', '/search', $q);
                $ids = array_map(fn($i) => $i['id']['videoId'], $d['items'] ?? []);
                $vids = $ids ? $yt->videosByIds($ids) : [];
                return ['results' => array_map(function ($v) use ($yt) {
                    $cv = $yt->compactVideo($v);
                    $cv['channel_title'] = $v['snippet']['channelTitle'] ?? '';
                    $cv['channel_id'] = $v['snippet']['channelId'] ?? '';
                    return $cv;
                }, $vids)];
            },
        ],

        /* ---------- stock media ---------- */
        [
            'name' => 'pixabay_search', 'title' => 'Search Pixabay images & videos', 'access' => 'none', 'readOnly' => true,
            'enabled' => fn() => media_source_enabled('pixabay') && pixabay_key(),
            'description' => 'Searches Pixabay for royalty-free photos, illustrations, vectors (type=image) or video clips (type=video) to use in thumbnails, B-roll, Shorts or intros. Returns URLs in several sizes (image: preview/web/large; video: tiny/small/medium/large with width, height, bytes), tags, author and a numbered preview grid so you can see the results. Use a result\'s best_url with set_thumbnail (image_url) or upload_video (source_url), or download it in your sandbox. Free to use without attribution, but mention that the media comes from Pixabay.',
            'schema' => S_obj([
                'query' => S_str('Search words (max 100 chars). English works best, or set lang.'),
                'type' => S_str('image (default) or video.', ['enum' => ['image', 'video']]),
                'image_type' => S_str('Images only: all | photo | illustration | vector.', ['enum' => ['all', 'photo', 'illustration', 'vector']]),
                'video_type' => S_str('Videos only: all | film | animation.', ['enum' => ['all', 'film', 'animation']]),
                'orientation' => S_str('Images only: all | horizontal | vertical (vertical = Shorts).', ['enum' => ['all', 'horizontal', 'vertical']]),
                'category' => S_str('Optional category.', ['enum' => PIXABAY_IMAGE_CATEGORIES]),
                'colors' => S_str('Images only, comma separated: grayscale, transparent, red, orange, yellow, green, turquoise, blue, lilac, pink, white, gray, black, brown.'),
                'min_width' => S_int('Minimum width in px (e.g. 1280 for thumbnails, 1920 for HD video).'),
                'min_height' => S_int('Minimum height in px.'),
                'editors_choice' => S_bool('Only Editor\'s Choice awards.'),
                'order' => S_str('popular (default) or latest.', ['enum' => ['popular', 'latest']]),
                'lang' => S_str('Query language code (en default; also de, fr, es, tr, ru, ja, ko, zh…). Arabic is not supported — translate the query to English.'),
                'per_page' => S_int('3-50 results (default 12).'),
                'page' => S_int('Page number.'),
                'include_preview' => S_bool('Return a numbered preview grid image (default true).'),
            ], ['query']),
            'run' => function ($a, $ctx) {
                $a['per_page'] = min(50, max(3, (int)($a['per_page'] ?? 12)));
                $res = pixabay_search($a);
                return media_result_content($res, ($a['include_preview'] ?? true) !== false && empty($ctx['admin']));
            },
        ],
        [
            'name' => 'wikimedia_search', 'title' => 'Search Wikimedia Commons', 'access' => 'none', 'readOnly' => true,
            'enabled' => fn() => media_source_enabled('wikimedia'),
            'description' => 'Searches Wikimedia Commons (no API key) for freely licensed images, videos or audio — great for real places, people, historical events, logos of public institutions, maps and diagrams. Returns file URL, thumbnail, size, author, license and a ready attribution line, plus a numbered preview grid. Set license=no_restrictions for public domain / CC0 only. Always credit the author unless public domain.',
            'schema' => S_obj([
                'query' => S_str('Search terms, e.g. "eiffel tower night".'),
                'media_type' => S_str('image (default) | video | audio.', ['enum' => ['image', 'video', 'audio']]),
                'license' => S_str('all (default) or no_restrictions (public domain / CC0 only).', ['enum' => ['all', 'no_restrictions']]),
                'limit' => S_int('Max results, default 9, max 50.'),
                'offset' => S_int('Skip results (pagination; use next_offset).'),
                'thumb_width' => S_int('Thumbnail width in px, default 400.'),
                'include_thumbnails' => S_bool('Return a numbered preview grid image (default true).'),
            ], ['query']),
            'run' => function ($a, $ctx) {
                $res = wikimedia_search($a);
                return media_result_content($res, ($a['include_thumbnails'] ?? true) !== false && empty($ctx['admin']));
            },
        ],
        [
            'name' => 'preview_image', 'title' => 'View an image', 'access' => 'none', 'readOnly' => true,
            'description' => 'Fetches one image (from Pixabay, Wikimedia, YouTube thumbnails) and returns it so you can look at it closely before using it — e.g. to check a thumbnail candidate.',
            'schema' => S_obj(['url' => S_str('Image URL (pixabay.com, wikimedia.org, ytimg.com).')], ['url']),
            'run' => function ($a, $ctx) {
                $url = (string)($a['url'] ?? '');
                if (!media_preview_allowed($url)) throw new UserError('Only https images from pixabay.com, wikimedia.org or YouTube can be previewed.');
                $r = http_request('GET', $url, ['follow' => true, 'timeout' => 30, 'headers' => ['User-Agent: ' . MEDIA_UA]]);
                if ($r['status'] !== 200) throw new UserError('Could not fetch image (HTTP ' . $r['status'] . ').');
                if (strlen($r['body']) > 4 * 1024 * 1024) throw new UserError('Image too large to preview (> 4 MB). Use a smaller size URL.');
                $mime = YouTube::sniffImage($r['body']) ?: (substr($r['body'], 8, 4) === 'WEBP' ? 'image/webp' : null);
                if (!$mime) throw new UserError('Not a supported image.');
                return ['__content' => [
                    ['type' => 'text', 'text' => $url . ' (' . round(strlen($r['body']) / 1024) . ' KB)'],
                    ['type' => 'image', 'data' => base64_encode($r['body']), 'mimeType' => $mime],
                ]];
            },
        ],

        /* ---------- Telegram bot ---------- */
        [
            'name' => 'telegram_chats', 'title' => 'Telegram: bot & chats', 'access' => 'none', 'readOnly' => true,
            'enabled' => 'tg_enabled',
            'description' => 'Shows the connected Telegram bot, the default chat and the chats it knows (people who sent /start, groups it is in, channels where it is admin). Use refresh=true to pull new chats from recent updates. Chats can then be addressed by id, @username or title in the other telegram_* tools.',
            'schema' => S_obj(['refresh' => S_bool('Fetch recent updates to discover new chats (default true).')]),
            'run' => function ($a, $ctx) {
                $note = null;
                if (($a['refresh'] ?? true) !== false) {
                    try { tg_updates(100, false); } catch (UserError $e) { $note = $e->getMessage(); }
                }
                $s = tg_settings_public();
                return [
                    'bot' => $s['bot'],
                    'default_chat' => $s['default_chat'] ?: null,
                    'allowed_chats' => tg_allowed_list() ?: 'any',
                    'chats' => $s['chats'],
                    'note' => $note ?? 'If a chat is missing: the person must send /start to the bot, or add the bot to the group / as admin of the channel, then refresh.',
                ];
            },
        ],
        [
            'name' => 'telegram_send_message', 'title' => 'Telegram: send message', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'tg_enabled',
            'description' => 'Sends a text message through the user\'s Telegram bot (to the default chat when chat is omitted). HTML formatting by default: <b>, <i>, <u>, <s>, <code>, <pre>, <a href="">, <blockquote>, <tg-spoiler>. Long texts are split automatically. Optional inline buttons: [[{"text":"Watch","url":"https://youtu.be/…"}]] or callback buttons [[{"text":"Yes","data":"yes"}]] (presses appear in telegram_read_messages).',
            'schema' => S_obj([
                'chat' => S_str('Chat id, @username/@channel or known chat title. Omit for the default chat.'),
                'text' => S_str('Message text.'),
                'parse_mode' => S_str('HTML (default) | MarkdownV2 | none', ['enum' => ['HTML', 'MarkdownV2', 'none']]),
                'buttons' => ['type' => 'array', 'description' => 'Rows of inline buttons: [[{"text":"…","url":"…"}],[{"text":"…","data":"…"}]]', 'items' => ['type' => 'array', 'items' => ['type' => 'object']]],
                'disable_preview' => S_bool('Hide link previews.'),
                'silent' => S_bool('Send without notification sound.'),
                'protect_content' => S_bool('Prevent forwarding / saving.'),
                'reply_to' => S_int('Reply to this message id.'),
                'thread_id' => S_int('Forum topic id (groups with topics).'),
            ], ['text']),
            'run' => function ($a, $ctx) {
                $chat = tg_chat($a['chat'] ?? null);
                $text = (string)($a['text'] ?? '');
                if (trim($text) === '') throw new UserError('text is empty');
                $parts = [];
                while (mb_strlen($text) > 4096) {
                    $cut = mb_strrpos(mb_substr($text, 0, 4096), "\n") ?: 4096;
                    $parts[] = mb_substr($text, 0, $cut);
                    $text = ltrim(mb_substr($text, $cut));
                }
                $parts[] = $text;
                $sent = [];
                foreach ($parts as $i => $part) {
                    $p = tg_common($i === count($parts) - 1 ? $a : array_diff_key($a, ['buttons' => 1])) + ['chat_id' => $chat, 'text' => $part];
                    if (!empty($a['disable_preview'])) $p['link_preview_options'] = ['is_disabled' => true];
                    $sent[] = tg_api('sendMessage', $p);
                }
                return count($sent) === 1 ? tg_sent_public($sent[0]) : tg_sent_public($sent);
            },
        ],
        [
            'name' => 'telegram_send_file', 'title' => 'Telegram: send photo / video / file', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'tg_enabled',
            'description' => 'Sends a photo, video, document (any file), audio, animation (GIF), voice, video_note or sticker. Source, one of: url (public link — Telegram fetches it; add download_first=true if Telegram cannot reach it or it is 20–50 MB), file_id (re-send something already on Telegram), upload_id (a file YOU sent from your sandbox via telegram_file_start — deleted from the server after sending), or base64 (tiny files only). Max 50 MB. Works great with YouTube thumbnails, Pixabay/Wikimedia results or your generated files.',
            'schema' => S_obj([
                'chat' => S_str('Chat id, @username or known title. Omit for the default chat.'),
                'type' => S_str('photo | video | document | audio | animation | voice | video_note | sticker (default document).', ['enum' => TG_MEDIA_TYPES]),
                'url' => S_str('Public URL of the file.'),
                'download_first' => S_bool('Let the server download the URL and upload it (for links Telegram cannot fetch).'),
                'file_id' => S_str('Telegram file_id to re-send.'),
                'upload_id' => S_int('From telegram_file_start, after the bytes were sent.'),
                'base64' => S_str('File content in base64 (small files).'),
                'filename' => S_str('File name to show (with base64 / download_first).'),
                'caption' => S_str('Caption (max 1024 chars, HTML by default).'),
                'parse_mode' => S_str('HTML (default) | MarkdownV2 | none', ['enum' => ['HTML', 'MarkdownV2', 'none']]),
                'spoiler' => S_bool('Blur photo/video as spoiler.'),
                'buttons' => ['type' => 'array', 'description' => 'Inline button rows, as in telegram_send_message.', 'items' => ['type' => 'array', 'items' => ['type' => 'object']]],
                'silent' => S_bool('No notification sound.'),
                'protect_content' => S_bool('Prevent forwarding / saving.'),
                'reply_to' => S_int('Reply to message id.'),
            ], ['type']),
            'run' => fn($a, $ctx) => tg_send_media($a),
        ],
        [
            'name' => 'telegram_send_album', 'title' => 'Telegram: send album', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'tg_enabled',
            'description' => 'Sends 2–10 photos/videos (or documents, or audios) grouped as one album. Each item: {"type":"photo|video|document|audio","url"|"file_id"|"upload_id":…, "caption":"…"}.',
            'schema' => S_obj([
                'chat' => S_str('Chat; omit for default.'),
                'items' => ['type' => 'array', 'description' => '2-10 media items.', 'items' => ['type' => 'object']],
                'silent' => S_bool('No notification sound.'),
            ], ['items']),
            'run' => fn($a, $ctx) => tg_send_album($a),
        ],
        [
            'name' => 'telegram_file_start', 'title' => 'Telegram: upload a file from your sandbox', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'tg_enabled',
            'description' => 'Prepares sending a file that YOU have (attached to the chat or generated in your sandbox, max 50 MB). Returns upload_id and a one-time put_url: send the bytes with curl -X PUT --data-binary @file "<put_url>&offset=0", then call telegram_send_file with upload_id. The server deletes its copy right after Telegram receives it.',
            'schema' => S_obj([
                'filename' => S_str('File name, e.g. report.pdf, clip.mp4.'),
                'size' => S_int('Exact size in bytes.'),
                'mime' => S_str('MIME type (optional).'),
            ], ['filename', 'size']),
            'run' => function ($a, $ctx) {
                $size = (int)($a['size'] ?? 0);
                if ($size <= 0) throw new UserError('size is required');
                if ($size > TG_MAX_UPLOAD) throw new UserError('Telegram bots can send files up to 50 MB.');
                $u = upload_create(0, 'tg', [], [
                    'filename' => mb_substr((string)$a['filename'], 0, 200),
                    'size' => $size,
                    'mime' => (string)($a['mime'] ?? 'application/octet-stream'),
                    'expires' => time() + 6 * 3600,
                ]);
                $put = base_url() . '/upload.php?t=' . $u['token'];
                return ['upload_id' => (int)$u['id'], 'put_url' => $put, 'curl' => 'curl -sS -X PUT --data-binary @"FILE" "' . $put . '&offset=0"', 'next' => 'Then call telegram_send_file with type and upload_id=' . $u['id'] . '.'];
            },
        ],
        [
            'name' => 'telegram_read_messages', 'title' => 'Telegram: read incoming messages', 'access' => 'none', 'readOnly' => true,
            'enabled' => 'tg_enabled',
            'description' => 'Reads recent messages / channel posts / button presses received by the bot (text, sender, chat, attached file info with file_id). mark_read=true confirms them so they are not returned next time. Use telegram_get_file to look at or use an attached file.',
            'schema' => S_obj(['limit' => S_int('1-100, default 30.'), 'mark_read' => S_bool('Confirm as read (default false).')]),
            'run' => fn($a, $ctx) => ['messages' => tg_updates((int)($a['limit'] ?? 30), !empty($a['mark_read']))],
        ],
        [
            'name' => 'telegram_get_file', 'title' => 'Telegram: open a received file', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'tg_enabled',
            'description' => 'Opens a file someone sent to the bot (by file_id, ≤ 20 MB). action=view returns images so you can see them and text files as text. action=youtube_upload uploads a received video straight to a YouTube channel (needs channel + title; same metadata as upload_video) — e.g. the user sends a clip to the bot and asks you to publish it.',
            'schema' => S_obj([
                'file_id' => S_str('file_id from telegram_read_messages.'),
                'action' => S_str('view (default) | youtube_upload', ['enum' => ['view', 'youtube_upload']]),
                'channel' => S_str('YouTube channel for youtube_upload.'),
                'title' => S_str('Video title for youtube_upload.'),
                'description' => S_str('Video description.'),
                'tags' => S_arr('Tags.'),
                'privacy' => S_str('private (default) | unlisted | public', ['enum' => ['private', 'unlisted', 'public']]),
                'publish_at' => S_str('Schedule (ISO 8601).'),
                'category_id' => S_str('Category id.'),
                'made_for_kids' => S_bool('Default false.'),
            ], ['file_id']),
            'run' => function ($a, $ctx) {
                if (($a['action'] ?? 'view') === 'youtube_upload') {
                    $c = tool_channel($a, 'full', $ctx);
                    if (empty($a['title'])) throw new UserError('title is required for youtube_upload');
                    [$tmp, $info] = tg_download((string)$a['file_id']);
                    $u = upload_create((int)$c['id'], 'mcp', upload_meta_from($a), ['filename' => $info['name'], 'size' => $info['size'], 'mime' => 'video/*', 'expires' => time() + 6 * 3600]);
                    rename($tmp, $u['path']);
                    upload_set((int)$u['id'], ['received' => $info['size'], 'status' => 'ready']);
                    return upload_step((int)$u['id'], 25) + ['next' => 'Poll upload_status until done.'];
                }
                [$tmp, $info] = tg_download((string)$a['file_id']);
                $bytes = file_get_contents($tmp);
                @unlink($tmp);
                $mime = YouTube::sniffImage($bytes) ?: (substr($bytes, 8, 4) === 'WEBP' ? 'image/webp' : null);
                if ($mime && strlen($bytes) <= 5 * 1024 * 1024) {
                    return ['__content' => [['type' => 'text', 'text' => json_encode($info)], ['type' => 'image', 'data' => base64_encode($bytes), 'mimeType' => $mime]]];
                }
                if (strlen($bytes) <= 200000 && mb_check_encoding($bytes, 'UTF-8') && !preg_match('/[\x00-\x08\x0E-\x1F]/', $bytes)) {
                    return $info + ['text' => $bytes];
                }
                return $info + ['note' => 'Binary file (' . strlen($bytes) . ' bytes). Use action=youtube_upload for videos, or re-send it with telegram_send_file file_id.'];
            },
        ],
        [
            'name' => 'telegram_manage_message', 'title' => 'Telegram: edit / delete / pin / forward', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'tg_enabled',
            'description' => 'Actions on a message: edit_text, edit_caption, delete, pin, unpin, forward (to to_chat), copy (to to_chat, without "forwarded from"), react (emoji, e.g. 👍 🔥 ❤).',
            'schema' => S_obj([
                'action' => S_str('edit_text | edit_caption | delete | pin | unpin | forward | copy | react', ['enum' => ['edit_text', 'edit_caption', 'delete', 'pin', 'unpin', 'forward', 'copy', 'react']]),
                'chat' => S_str('Chat of the message; omit for default.'),
                'message_id' => S_int('Message id.'),
                'text' => S_str('New text / caption.'),
                'parse_mode' => S_str('HTML (default) | MarkdownV2 | none'),
                'to_chat' => S_str('Destination chat for forward / copy.'),
                'emoji' => S_str('Reaction emoji for react.'),
                'silent' => S_bool('Pin without notification.'),
            ], ['action', 'message_id']),
            'run' => function ($a, $ctx) {
                $chat = tg_chat($a['chat'] ?? null);
                $mid = (int)$a['message_id'];
                $pm = ($a['parse_mode'] ?? 'HTML') === 'none' ? null : ($a['parse_mode'] ?? 'HTML');
                switch ($a['action']) {
                    case 'edit_text': tg_api('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => (string)($a['text'] ?? ''), 'parse_mode' => $pm]); break;
                    case 'edit_caption': tg_api('editMessageCaption', ['chat_id' => $chat, 'message_id' => $mid, 'caption' => (string)($a['text'] ?? ''), 'parse_mode' => $pm]); break;
                    case 'delete': tg_api('deleteMessage', ['chat_id' => $chat, 'message_id' => $mid]); break;
                    case 'pin': tg_api('pinChatMessage', ['chat_id' => $chat, 'message_id' => $mid, 'disable_notification' => !empty($a['silent'])]); break;
                    case 'unpin': tg_api('unpinChatMessage', ['chat_id' => $chat, 'message_id' => $mid]); break;
                    case 'forward': return tg_sent_public(tg_api('forwardMessage', ['chat_id' => tg_chat($a['to_chat'] ?? ''), 'from_chat_id' => $chat, 'message_id' => $mid]));
                    case 'copy': return ['ok' => true, 'message_id' => tg_api('copyMessage', ['chat_id' => tg_chat($a['to_chat'] ?? ''), 'from_chat_id' => $chat, 'message_id' => $mid])['message_id'] ?? null];
                    case 'react': tg_api('setMessageReaction', ['chat_id' => $chat, 'message_id' => $mid, 'reaction' => [['type' => 'emoji', 'emoji' => (string)($a['emoji'] ?? '👍')]]]); break;
                    default: throw new UserError('Unknown action');
                }
                return ['ok' => true];
            },
        ],
        [
            'name' => 'telegram_api', 'title' => 'Telegram: raw Bot API call', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'tg_enabled',
            'description' => 'Calls any Telegram Bot API method directly for full control (https://core.telegram.org/bots/api): e.g. sendPoll, sendLocation, sendDice, getChat, getChatMemberCount, setChatTitle, setChatDescription, createChatInviteLink, banChatMember, setMyCommands, setMyDescription, sendChatAction… params is the JSON body; chat_id defaults to the default chat when the method needs one. logOut/close are blocked. Confirm with the user before destructive or moderation actions.',
            'schema' => S_obj([
                'method' => S_str('Bot API method name, e.g. sendPoll.'),
                'params' => ['type' => 'object', 'description' => 'Method parameters.'],
            ], ['method']),
            'run' => function ($a, $ctx) {
                $params = is_array($a['params'] ?? null) ? $a['params'] : [];
                if (isset($params['chat_id'])) $params['chat_id'] = tg_chat($params['chat_id']);
                elseif (preg_match('/^(send|pin|unpin|get[A-Z]\w*Chat|setChat|ban|unban|restrict|promote|export|createChat|editMessage|delete|copy|forward)/', (string)$a['method']) && setting('tg_default_chat', '') !== '') $params['chat_id'] = tg_chat(null);
                return ['result' => tg_api((string)$a['method'], $params)];
            },
        ],

        /* ---------- GitHub ---------- */
        [
            'name' => 'github_accounts', 'title' => 'GitHub: accounts', 'access' => 'none', 'readOnly' => true,
            'enabled' => 'gh_accounts_any',
            'description' => 'Lists the GitHub accounts connected to this site (users and organizations), whether each one can be used for git through the GitHub App, its AI access (read / write), commit identity and allowed repositories. Start here, then call github_session to work with real git.',
            'schema' => S_obj([]),
            'run' => function ($a, $ctx) {
                $rows = db_all('SELECT * FROM gh_accounts WHERE installation_id > 0 OR pat_enc IS NOT NULL ORDER BY login');
                if (empty($ctx['admin'])) $rows = array_values(array_filter($rows, fn($r) => $r['ai_access'] !== 'none'));
                return ['accounts' => array_map(function ($r) {
                    $p = gh_account_public($r);
                    unset($p['commit_name_custom'], $p['commit_email_custom']);
                    return $p;
                }, $rows), 'how_to_work' => 'For coding work call github_session (account, repos) to get a 1-hour token, then use git in your sandbox. Use the other github_* tools for PRs, merges, Actions, issues and releases.'];
            },
        ],
        [
            'name' => 'github_session', 'title' => 'GitHub: start a git session', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Issues a short-lived (1 hour) GitHub token limited to the repositories you name, plus ready commands (git identity + shallow clone URL). Use it to run REAL git in your sandbox: clone, branch, commit, push, pull, merge, rebase, cherry-pick, tag… — fastest way to work on code. write=false gives a read-only token. The token is revoked automatically after an hour; call github_end_session when done. Never print the token back to the user.',
            'schema' => S_obj([
                'account' => S_str('GitHub login of the account that owns the repositories.'),
                'repos' => S_arr('Repository names (e.g. ["Star2D","Safrati"]). Max 500.'),
                'write' => S_bool('Allow push (default true).'),
                'all_repos' => S_bool('Token for every repository of the installation (only if repos cannot be listed).'),
            ]),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                $write = ($a['write'] ?? true) !== false;
                gh_access($acc, $write ? 'full' : 'read', $ctx);
                $res = gh_session($acc, (array)($a['repos'] ?? []), $write, !empty($a['all_repos']));
                log_activity('mcp', 'github_session', null, ['account' => $acc['login'], 'repos' => $res['repositories'], 'write' => $write]);
                return $res;
            },
        ],
        [
            'name' => 'github_end_session', 'title' => 'GitHub: end git session', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Revokes a session token from github_session immediately (or all active ones with all=true). Call it when you finished pushing.',
            'schema' => S_obj(['session_id' => S_int('Session id from github_session.'), 'all' => S_bool('Revoke every active session.')]),
            'run' => function ($a, $ctx) {
                $rows = !empty($a['all']) ? db_all('SELECT * FROM gh_tokens WHERE revoked = 0') : db_all('SELECT * FROM gh_tokens WHERE id = ?', [(int)($a['session_id'] ?? 0)]);
                if (!$rows) throw new UserError('Session not found.');
                foreach ($rows as $r) gh_revoke_session($r);
                return ['ok' => true, 'revoked' => count($rows)];
            },
        ],
        [
            'name' => 'github_repos', 'title' => 'GitHub: repositories', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Repository management. list (repos the account can use), get (details, default branch, size), branches (list), create (name, private, description, auto_init), fork (repo, to_org?), update (description, homepage, private, default_branch, has_issues…), delete (confirm=true, only after the user explicitly agrees), create_branch (branch, from), delete_branch (branch, confirm=true), compare (base, head: commits & changed files), commits (recent log of a branch/path).',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'action' => S_str('list | get | branches | create | fork | update | delete | create_branch | delete_branch | compare | commits', ['enum' => ['list', 'get', 'branches', 'create', 'fork', 'update', 'delete', 'create_branch', 'delete_branch', 'compare', 'commits']]),
                'repo' => S_str('Repository name or owner/repo.'),
                'name' => S_str('New repository name (create).'),
                'private' => S_bool('Private repository (create/update).'),
                'description' => S_str('Description.'),
                'auto_init' => S_bool('Create with an initial README (create).'),
                'branch' => S_str('Branch name.'),
                'from' => S_str('Source branch / sha for create_branch (default: default branch).'),
                'base' => S_str('Base for compare.'),
                'head' => S_str('Head for compare.'),
                'path' => S_str('Filter commits by path.'),
                'settings' => ['type' => 'object', 'description' => 'Fields for update (GitHub repo PATCH body).'],
                'to_org' => S_str('Organization to fork into.'),
                'confirm' => S_bool('Required true for delete actions.'),
                'page' => S_int('Page for list (100 per page).'),
            ], ['action']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                $act = $a['action'];
                $write = !in_array($act, ['list', 'get', 'branches', 'compare', 'commits'], true);
                gh_access($acc, $write ? 'full' : 'read', $ctx);
                if ($act === 'list') {
                    if (!empty($acc['installation_id'])) {
                        $d = gh_call($acc, 'GET', '/installation/repositories', null, ['per_page' => 100, 'page' => max(1, (int)($a['page'] ?? 1))])['data'];
                        $list = $d['repositories'] ?? [];
                    } else {
                        $list = gh_call($acc, 'GET', '/user/repos', null, ['per_page' => 100, 'page' => max(1, (int)($a['page'] ?? 1)), 'sort' => 'pushed'])['data'] ?? [];
                    }
                    $allowed = gh_allowed($acc);
                    $out = [];
                    foreach ($list as $r) {
                        if ($allowed && !in_array(strtolower($r['name']), $allowed, true) && !in_array(strtolower($r['full_name']), $allowed, true)) continue;
                        $out[] = ['name' => $r['name'], 'full_name' => $r['full_name'], 'private' => $r['private'], 'default_branch' => $r['default_branch'], 'pushed_at' => $r['pushed_at'], 'size_kb' => $r['size'], 'language' => $r['language'], 'description' => $r['description'], 'url' => $r['html_url']];
                    }
                    return ['repositories' => $out, 'count' => count($out)];
                }
                if ($act === 'create') {
                    $name = trim((string)($a['name'] ?? $a['repo'] ?? ''));
                    if ($name === '') throw new UserError('name is required');
                    $body = ['name' => $name, 'private' => (bool)($a['private'] ?? true), 'description' => (string)($a['description'] ?? ''), 'auto_init' => (bool)($a['auto_init'] ?? true)];
                    $isOrg = ($acc['account_type'] ?? '') === 'Organization';
                    if (!$isOrg && empty($acc['pat_enc'])) throw new UserError('Creating a repository on a personal account needs the optional admin token for ' . $acc['login'] . ' (dashboard → GitHub). GitHub App tokens cannot do this.');
                    $r = gh_call($acc, 'POST', $isOrg ? '/orgs/' . $acc['login'] . '/repos' : '/user/repos', $body, [], true)['data'];
                    if (!empty($acc['installation_id']) && ($acc['repo_selection'] ?? 'all') !== 'all') $r['note'] = 'The App is installed on selected repositories only — add this new repository to the installation on GitHub to use github_session with it.';
                    return ['ok' => true, 'full_name' => $r['full_name'], 'url' => $r['html_url'], 'default_branch' => $r['default_branch'] ?? null, 'note' => $r['note'] ?? null];
                }
                [$o, $n] = gh_repo($acc, (string)($a['repo'] ?? ''));
                $base = "/repos/$o/$n";
                switch ($act) {
                    case 'get':
                        $r = gh_call($acc, 'GET', $base)['data'];
                        return ['full_name' => $r['full_name'], 'private' => $r['private'], 'default_branch' => $r['default_branch'], 'description' => $r['description'], 'size_kb' => $r['size'], 'language' => $r['language'], 'open_issues' => $r['open_issues_count'], 'stars' => $r['stargazers_count'], 'pushed_at' => $r['pushed_at'], 'url' => $r['html_url'], 'permissions' => $r['permissions'] ?? null];
                    case 'branches':
                        $b = gh_call($acc, 'GET', "$base/branches", null, ['per_page' => 100])['data'];
                        return ['branches' => array_map(fn($x) => ['name' => $x['name'], 'sha' => $x['commit']['sha'], 'protected' => $x['protected'] ?? false], $b)];
                    case 'commits':
                        $q = ['per_page' => 30];
                        if (!empty($a['branch'])) $q['sha'] = $a['branch'];
                        if (!empty($a['path'])) $q['path'] = $a['path'];
                        $c = gh_call($acc, 'GET', "$base/commits", null, $q)['data'];
                        return ['commits' => array_map(fn($x) => ['sha' => substr($x['sha'], 0, 10), 'message' => str_limit(strtok($x['commit']['message'], "\n") ?: '', 120), 'author' => $x['commit']['author']['name'] ?? '', 'date' => $x['commit']['author']['date'] ?? ''], $c)];
                    case 'compare':
                        $c = gh_call($acc, 'GET', "$base/compare/" . rawurlencode((string)$a['base']) . '...' . rawurlencode((string)$a['head']))['data'];
                        return ['status' => $c['status'], 'ahead_by' => $c['ahead_by'], 'behind_by' => $c['behind_by'], 'commits' => array_map(fn($x) => substr($x['sha'], 0, 10) . ' ' . str_limit(strtok($x['commit']['message'], "\n") ?: '', 100), array_slice($c['commits'], -50)), 'files' => array_map(fn($f) => ['file' => $f['filename'], 'status' => $f['status'], '+' => $f['additions'], '-' => $f['deletions']], array_slice($c['files'] ?? [], 0, 300))];
                    case 'fork':
                        $r = gh_call($acc, 'POST', "$base/forks", !empty($a['to_org']) ? ['organization' => $a['to_org']] : new stdClass(), [], true)['data'];
                        return ['ok' => true, 'full_name' => $r['full_name'], 'url' => $r['html_url']];
                    case 'update':
                        $body = is_array($a['settings'] ?? null) ? $a['settings'] : [];
                        foreach (['description', 'private'] as $k) if (isset($a[$k])) $body[$k] = $a[$k];
                        if (!$body) throw new UserError('Nothing to update.');
                        $r = gh_call($acc, 'PATCH', $base, $body, [], true)['data'];
                        return ['ok' => true, 'full_name' => $r['full_name']];
                    case 'delete':
                        if (($a['confirm'] ?? false) !== true) throw new UserError('Deleting a repository is permanent. Set confirm=true only after the user explicitly approved deleting ' . "$o/$n.");
                        gh_call($acc, 'DELETE', $base, null, [], true);
                        return ['ok' => true, 'deleted' => "$o/$n"];
                    case 'create_branch':
                        if (empty($a['branch'])) throw new UserError('branch is required');
                        $from = $a['from'] ?? gh_call($acc, 'GET', $base)['data']['default_branch'];
                        $sha = preg_match('/^[0-9a-f]{40}$/', (string)$from) ? $from : gh_call($acc, 'GET', "$base/git/ref/heads/" . rawurlencode((string)$from))['data']['object']['sha'];
                        gh_call($acc, 'POST', "$base/git/refs", ['ref' => 'refs/heads/' . $a['branch'], 'sha' => $sha]);
                        return ['ok' => true, 'branch' => $a['branch'], 'from' => $from, 'sha' => $sha];
                    case 'delete_branch':
                        if (($a['confirm'] ?? false) !== true) throw new UserError('Set confirm=true to delete the branch.');
                        gh_call($acc, 'DELETE', "$base/git/refs/heads/" . rawurlencode((string)$a['branch']));
                        return ['ok' => true, 'deleted_branch' => $a['branch']];
                }
                throw new UserError('Unknown action');
            },
        ],
        [
            'name' => 'github_read', 'title' => 'GitHub: read files', 'access' => 'none', 'readOnly' => true,
            'enabled' => 'gh_accounts_any',
            'description' => 'Reads a file or lists a folder of a repository without cloning (quick look). path empty = root. For a full recursive file list set tree=true. For real work on many files prefer github_session + git clone.',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'repo' => S_str('Repository name or owner/repo.'),
                'path' => S_str('File or folder path.'),
                'ref' => S_str('Branch, tag or sha (default branch if omitted).'),
                'tree' => S_bool('Return the whole recursive file tree (paths + sizes).'),
            ], ['repo']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                gh_access($acc, 'read', $ctx);
                [$o, $n] = gh_repo($acc, (string)$a['repo']);
                $q = !empty($a['ref']) ? ['ref' => $a['ref']] : [];
                if (!empty($a['tree'])) {
                    $ref = $a['ref'] ?? gh_call($acc, 'GET', "/repos/$o/$n")['data']['default_branch'];
                    $t = gh_call($acc, 'GET', "/repos/$o/$n/git/trees/" . rawurlencode((string)$ref), null, ['recursive' => 1])['data'];
                    $files = array_map(fn($x) => $x['path'] . ($x['type'] === 'tree' ? '/' : ' (' . ($x['size'] ?? 0) . ' B)'), array_slice($t['tree'] ?? [], 0, 5000));
                    return ['ref' => $ref, 'truncated' => $t['truncated'] ?? false, 'count' => count($t['tree'] ?? []), 'paths' => $files];
                }
                $path = trim((string)($a['path'] ?? ''), '/');
                $d = gh_call($acc, 'GET', "/repos/$o/$n/contents/" . str_replace('%2F', '/', rawurlencode($path)), null, $q)['data'];
                if (isset($d[0]) || $d === []) {
                    return ['path' => $path ?: '/', 'entries' => array_map(fn($e) => ['name' => $e['name'], 'type' => $e['type'], 'size' => $e['size'] ?? 0], $d)];
                }
                if (($d['encoding'] ?? '') === 'base64' && isset($d['content'])) $raw = base64_decode($d['content']);
                else $raw = base64_decode(gh_call($acc, 'GET', "/repos/$o/$n/git/blobs/" . $d['sha'])['data']['content'] ?? '');
                $binary = !mb_check_encoding($raw, 'UTF-8') || preg_match('/[\x00-\x08\x0E-\x1F]/', substr($raw, 0, 8000));
                return ['path' => $d['path'], 'size' => $d['size'], 'sha' => $d['sha'], 'binary' => (bool)$binary, 'content' => $binary ? null : mb_substr($raw, 0, 300000), 'truncated' => !$binary && mb_strlen($raw) > 300000];
            },
        ],
        [
            'name' => 'github_commit_files', 'title' => 'GitHub: commit files (no clone)', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Creates ONE commit with any number of file additions / edits / deletions directly through the API (no clone needed) — good for quick edits. changes: [{"path":"src/a.js","content":"…"}, {"path":"img.png","base64":"…"}, {"path":"old.txt","delete":true}]. If branch does not exist it is created from from_branch (default branch). Uses the account\'s commit name/email.',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'repo' => S_str('Repository.'),
                'branch' => S_str('Target branch.'),
                'message' => S_str('Commit message.'),
                'changes' => ['type' => 'array', 'description' => 'File changes.', 'items' => ['type' => 'object']],
                'from_branch' => S_str('Base when creating a new branch.'),
            ], ['repo', 'branch', 'message', 'changes']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                gh_access($acc, 'full', $ctx);
                [$o, $n] = gh_repo($acc, (string)$a['repo']);
                $r = gh_commit_files($acc, $o, $n, (string)$a['branch'], (string)$a['message'], (array)$a['changes'], $a['from_branch'] ?? null);
                log_activity('mcp', 'github_commit', null, ['repo' => "$o/$n", 'branch' => $a['branch'], 'commit' => $r['commit'], 'files' => $r['files']]);
                return $r;
            },
        ],
        [
            'name' => 'github_merge', 'title' => 'GitHub: merge branches', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Merges head (branch or sha) into base on GitHub (like git merge, creates a merge commit). Returns "already up to date" when nothing to merge, or the conflict error. To merge a pull request use github_pr action=merge.',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'repo' => S_str('Repository.'),
                'base' => S_str('Branch receiving the changes.'),
                'head' => S_str('Branch or sha to merge in.'),
                'message' => S_str('Merge commit message.'),
            ], ['repo', 'base', 'head']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                gh_access($acc, 'full', $ctx);
                [$o, $n] = gh_repo($acc, (string)$a['repo']);
                $body = ['base' => $a['base'], 'head' => $a['head']];
                if (!empty($a['message'])) $body['commit_message'] = $a['message'];
                try {
                    $r = gh_call($acc, 'POST', "/repos/$o/$n/merges", $body);
                } catch (UserError $e) {
                    if (strpos($e->getMessage(), '409') !== false) throw new UserError('Merge conflict between ' . $a['head'] . ' and ' . $a['base'] . '. Resolve it with git (github_session), then push.');
                    throw $e;
                }
                if ($r['status'] === 204) return ['ok' => true, 'result' => 'already up to date'];
                log_activity('mcp', 'github_merge', null, ['repo' => "$o/$n", 'base' => $a['base'], 'head' => $a['head']]);
                return ['ok' => true, 'commit' => $r['data']['sha'] ?? null, 'url' => $r['data']['html_url'] ?? null];
            },
        ],
        [
            'name' => 'github_pr', 'title' => 'GitHub: pull requests', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Pull requests: list (state open|closed|all), get (number: details + changed files), create (title, head, base, body, draft), update (number, title/body/base/state), merge (number, method merge|squash|rebase, title?, message?), comment (number, body), review (number, event APPROVE|REQUEST_CHANGES|COMMENT, body), close (number).',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'repo' => S_str('Repository.'),
                'action' => S_str('list | get | create | update | merge | comment | review | close', ['enum' => ['list', 'get', 'create', 'update', 'merge', 'comment', 'review', 'close']]),
                'number' => S_int('PR number.'),
                'title' => S_str('Title.'),
                'body' => S_str('Description / comment / review text.'),
                'head' => S_str('Source branch (create). Use owner:branch for forks.'),
                'base' => S_str('Target branch.'),
                'draft' => S_bool('Create as draft.'),
                'state' => S_str('open | closed | all'),
                'method' => S_str('merge | squash | rebase', ['enum' => ['merge', 'squash', 'rebase']]),
                'message' => S_str('Merge commit message.'),
                'event' => S_str('APPROVE | REQUEST_CHANGES | COMMENT'),
            ], ['repo', 'action']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                $act = $a['action'];
                gh_access($acc, in_array($act, ['list', 'get'], true) ? 'read' : 'full', $ctx);
                [$o, $n] = gh_repo($acc, (string)$a['repo']);
                $base = "/repos/$o/$n/pulls";
                $num = (int)($a['number'] ?? 0);
                $pr = fn($p) => ['number' => $p['number'], 'title' => $p['title'], 'state' => $p['state'], 'draft' => $p['draft'] ?? false, 'head' => $p['head']['ref'] ?? null, 'base' => $p['base']['ref'] ?? null, 'author' => $p['user']['login'] ?? null, 'mergeable' => $p['mergeable'] ?? null, 'url' => $p['html_url']];
                switch ($act) {
                    case 'list':
                        return ['pulls' => array_map($pr, gh_call($acc, 'GET', $base, null, ['state' => $a['state'] ?? 'open', 'per_page' => 50])['data'])];
                    case 'get':
                        $p = gh_call($acc, 'GET', "$base/$num")['data'];
                        $files = gh_call($acc, 'GET', "$base/$num/files", null, ['per_page' => 100])['data'];
                        return $pr($p) + ['body' => $p['body'], 'commits' => $p['commits'] ?? null, 'files' => array_map(fn($f) => ['file' => $f['filename'], 'status' => $f['status'], '+' => $f['additions'], '-' => $f['deletions']], $files)];
                    case 'create':
                        $p = gh_call($acc, 'POST', $base, ['title' => (string)($a['title'] ?? ''), 'head' => (string)($a['head'] ?? ''), 'base' => (string)($a['base'] ?? 'main'), 'body' => (string)($a['body'] ?? ''), 'draft' => (bool)($a['draft'] ?? false)])['data'];
                        return ['ok' => true] + $pr($p);
                    case 'update':
                        $body = array_filter(['title' => $a['title'] ?? null, 'body' => $a['body'] ?? null, 'base' => $a['base'] ?? null, 'state' => $a['state'] ?? null], fn($v) => $v !== null);
                        return ['ok' => true] + $pr(gh_call($acc, 'PATCH', "$base/$num", $body)['data']);
                    case 'merge':
                        $body = ['merge_method' => $a['method'] ?? 'merge'];
                        if (!empty($a['title'])) $body['commit_title'] = $a['title'];
                        if (!empty($a['message'])) $body['commit_message'] = $a['message'];
                        $r = gh_call($acc, 'PUT', "$base/$num/merge", $body)['data'];
                        log_activity('mcp', 'github_pr_merge', null, ['repo' => "$o/$n", 'pr' => $num]);
                        return ['ok' => (bool)($r['merged'] ?? false), 'sha' => $r['sha'] ?? null, 'message' => $r['message'] ?? null];
                    case 'comment':
                        $c = gh_call($acc, 'POST', "/repos/$o/$n/issues/$num/comments", ['body' => (string)($a['body'] ?? '')])['data'];
                        return ['ok' => true, 'url' => $c['html_url'] ?? null];
                    case 'review':
                        $r = gh_call($acc, 'POST', "$base/$num/reviews", ['event' => $a['event'] ?? 'COMMENT', 'body' => (string)($a['body'] ?? '')])['data'];
                        return ['ok' => true, 'state' => $r['state'] ?? null];
                    case 'close':
                        return ['ok' => true] + $pr(gh_call($acc, 'PATCH', "$base/$num", ['state' => 'closed'])['data']);
                }
                throw new UserError('Unknown action');
            },
        ],
        [
            'name' => 'github_actions', 'title' => 'GitHub: Actions (CI)', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'GitHub Actions: workflows (list), runs (recent runs, optional branch/workflow filter), run (run_id: status + jobs and failed steps), logs (run_id: text of failed job logs, tail), dispatch (workflow file name or id, ref, inputs), rerun (run_id, failed_only), cancel (run_id), artifacts (run_id).',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'repo' => S_str('Repository.'),
                'action' => S_str('workflows | runs | run | logs | dispatch | rerun | cancel | artifacts', ['enum' => ['workflows', 'runs', 'run', 'logs', 'dispatch', 'rerun', 'cancel', 'artifacts']]),
                'run_id' => S_int('Run id.'),
                'workflow' => S_str('Workflow file name (build.yml) or id.'),
                'ref' => S_str('Branch for dispatch (default: default branch).'),
                'inputs' => ['type' => 'object', 'description' => 'workflow_dispatch inputs.'],
                'branch' => S_str('Filter runs by branch.'),
                'failed_only' => S_bool('Rerun only failed jobs.'),
            ], ['repo', 'action']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                $act = $a['action'];
                gh_access($acc, in_array($act, ['dispatch', 'rerun', 'cancel'], true) ? 'full' : 'read', $ctx);
                [$o, $n] = gh_repo($acc, (string)$a['repo']);
                $base = "/repos/$o/$n/actions";
                $rid = (int)($a['run_id'] ?? 0);
                switch ($act) {
                    case 'workflows':
                        return ['workflows' => array_map(fn($w) => ['id' => $w['id'], 'name' => $w['name'], 'file' => basename($w['path']), 'state' => $w['state']], gh_call($acc, 'GET', "$base/workflows")['data']['workflows'] ?? [])];
                    case 'runs':
                        $q = ['per_page' => 20];
                        if (!empty($a['branch'])) $q['branch'] = $a['branch'];
                        $path = !empty($a['workflow']) ? "$base/workflows/" . rawurlencode((string)$a['workflow']) . '/runs' : "$base/runs";
                        return ['runs' => array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'branch' => $r['head_branch'], 'status' => $r['status'], 'conclusion' => $r['conclusion'], 'event' => $r['event'], 'commit' => substr($r['head_sha'], 0, 10), 'created_at' => $r['created_at'], 'url' => $r['html_url']], gh_call($acc, 'GET', $path, null, $q)['data']['workflow_runs'] ?? [])];
                    case 'run':
                        $r = gh_call($acc, 'GET', "$base/runs/$rid")['data'];
                        $jobs = gh_call($acc, 'GET', "$base/runs/$rid/jobs")['data']['jobs'] ?? [];
                        return ['id' => $r['id'], 'status' => $r['status'], 'conclusion' => $r['conclusion'], 'url' => $r['html_url'], 'jobs' => array_map(fn($j) => ['id' => $j['id'], 'name' => $j['name'], 'status' => $j['status'], 'conclusion' => $j['conclusion'], 'failed_steps' => array_values(array_map(fn($s) => $s['name'], array_filter($j['steps'] ?? [], fn($s) => ($s['conclusion'] ?? '') === 'failure')))], $jobs)];
                    case 'logs':
                        $jobs = gh_call($acc, 'GET', "$base/runs/$rid/jobs")['data']['jobs'] ?? [];
                        $out = [];
                        foreach ($jobs as $j) {
                            if (!in_array($j['conclusion'] ?? '', ['failure', 'cancelled', 'timed_out'], true) && count($jobs) > 1) continue;
                            $r = http_request('GET', GH_API . "/repos/$o/$n/actions/jobs/{$j['id']}/logs", ['follow' => true, 'timeout' => 60, 'headers' => ['Authorization: ' . gh_auth($acc), 'User-Agent: ' . GH_UA, 'Accept: application/vnd.github+json']]);
                            $txt = preg_replace('/^\d{4}-\d\d-\d\dT[\d:.]+Z /m', '', $r['body']);
                            $out[] = ['job' => $j['name'], 'conclusion' => $j['conclusion'], 'log_tail' => mb_substr($txt, -15000)];
                        }
                        return ['logs' => $out];
                    case 'dispatch':
                        if (empty($a['workflow'])) throw new UserError('workflow is required');
                        $ref = $a['ref'] ?? gh_call($acc, 'GET', "/repos/$o/$n")['data']['default_branch'];
                        gh_call($acc, 'POST', "$base/workflows/" . rawurlencode((string)$a['workflow']) . '/dispatches', ['ref' => $ref, 'inputs' => (object)($a['inputs'] ?? [])]);
                        return ['ok' => true, 'note' => 'Started. Check with action=runs in a few seconds.'];
                    case 'rerun':
                        gh_call($acc, 'POST', "$base/runs/$rid/" . (!empty($a['failed_only']) ? 'rerun-failed-jobs' : 'rerun'));
                        return ['ok' => true];
                    case 'cancel':
                        gh_call($acc, 'POST', "$base/runs/$rid/cancel");
                        return ['ok' => true];
                    case 'artifacts':
                        return ['artifacts' => array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name'], 'size' => $x['size_in_bytes'], 'expired' => $x['expired']], gh_call($acc, 'GET', "$base/runs/$rid/artifacts")['data']['artifacts'] ?? []), 'note' => 'Download an artifact in your sandbox with the github_session token: curl -L -H "Authorization: Bearer TOKEN" ' . GH_API . "/repos/$o/$n/actions/artifacts/ID/zip -o a.zip"];
                }
                throw new UserError('Unknown action');
            },
        ],
        [
            'name' => 'github_issues', 'title' => 'GitHub: issues & releases', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Issues: list, get (with comments), create (title, body, labels), update (number, title/body/state/labels), comment (number, body). Releases: releases (list), release_create (tag, name, body, target branch, draft, prerelease) — upload release files from your sandbox with the github_session token to the returned upload_url.',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'repo' => S_str('Repository.'),
                'action' => S_str('list | get | create | update | comment | releases | release_create', ['enum' => ['list', 'get', 'create', 'update', 'comment', 'releases', 'release_create']]),
                'number' => S_int('Issue number.'),
                'title' => S_str('Title / release name.'),
                'body' => S_str('Body / comment / release notes.'),
                'state' => S_str('open | closed | all'),
                'labels' => S_arr('Labels.'),
                'tag' => S_str('Release tag, e.g. v1.2.0.'),
                'target' => S_str('Branch or sha for the release tag.'),
                'draft' => S_bool('Draft release.'),
                'prerelease' => S_bool('Pre-release.'),
            ], ['repo', 'action']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                $act = $a['action'];
                gh_access($acc, in_array($act, ['list', 'get', 'releases'], true) ? 'read' : 'full', $ctx);
                [$o, $n] = gh_repo($acc, (string)$a['repo']);
                $base = "/repos/$o/$n";
                $num = (int)($a['number'] ?? 0);
                $is = fn($i) => ['number' => $i['number'], 'title' => $i['title'], 'state' => $i['state'], 'labels' => array_map(fn($l) => $l['name'], $i['labels'] ?? []), 'author' => $i['user']['login'] ?? null, 'comments' => $i['comments'] ?? 0, 'url' => $i['html_url'], 'is_pr' => isset($i['pull_request'])];
                switch ($act) {
                    case 'list': return ['issues' => array_map($is, gh_call($acc, 'GET', "$base/issues", null, ['state' => $a['state'] ?? 'open', 'per_page' => 50])['data'])];
                    case 'get':
                        $i = gh_call($acc, 'GET', "$base/issues/$num")['data'];
                        $c = gh_call($acc, 'GET', "$base/issues/$num/comments", null, ['per_page' => 50])['data'];
                        return $is($i) + ['body' => $i['body'], 'thread' => array_map(fn($x) => ['author' => $x['user']['login'] ?? '', 'body' => $x['body'], 'date' => $x['created_at']], $c)];
                    case 'create': return ['ok' => true] + $is(gh_call($acc, 'POST', "$base/issues", array_filter(['title' => (string)($a['title'] ?? ''), 'body' => $a['body'] ?? null, 'labels' => $a['labels'] ?? null], fn($v) => $v !== null))['data']);
                    case 'update': return ['ok' => true] + $is(gh_call($acc, 'PATCH', "$base/issues/$num", array_filter(['title' => $a['title'] ?? null, 'body' => $a['body'] ?? null, 'state' => $a['state'] ?? null, 'labels' => $a['labels'] ?? null], fn($v) => $v !== null))['data']);
                    case 'comment': $c = gh_call($acc, 'POST', "$base/issues/$num/comments", ['body' => (string)($a['body'] ?? '')])['data']; return ['ok' => true, 'url' => $c['html_url'] ?? null];
                    case 'releases': return ['releases' => array_map(fn($r) => ['id' => $r['id'], 'tag' => $r['tag_name'], 'name' => $r['name'], 'draft' => $r['draft'], 'prerelease' => $r['prerelease'], 'published_at' => $r['published_at'], 'assets' => array_map(fn($x) => $x['name'], $r['assets'] ?? []), 'url' => $r['html_url']], gh_call($acc, 'GET', "$base/releases", null, ['per_page' => 20])['data'])];
                    case 'release_create':
                        if (empty($a['tag'])) throw new UserError('tag is required');
                        $r = gh_call($acc, 'POST', "$base/releases", array_filter(['tag_name' => $a['tag'], 'name' => $a['title'] ?? $a['tag'], 'body' => $a['body'] ?? '', 'target_commitish' => $a['target'] ?? null, 'draft' => (bool)($a['draft'] ?? false), 'prerelease' => (bool)($a['prerelease'] ?? false)], fn($v) => $v !== null))['data'];
                        return ['ok' => true, 'id' => $r['id'], 'url' => $r['html_url'], 'upload_url' => preg_replace('/\{.*\}$/', '', $r['upload_url']), 'upload_hint' => 'curl -X POST -H "Authorization: Bearer TOKEN" -H "Content-Type: application/octet-stream" --data-binary @app.apk "UPLOAD_URL?name=app.apk"'];
                }
                throw new UserError('Unknown action');
            },
        ],
        [
            'name' => 'github_api', 'title' => 'GitHub: raw API call', 'access' => 'none', 'readOnly' => false,
            'enabled' => 'gh_accounts_any',
            'description' => 'Calls any GitHub REST endpoint for full control (https://docs.github.com/rest), e.g. GET /repos/{owner}/{repo}/contents/…, PUT /repos/…/collaborators/{user}, POST /repos/…/hooks, GET /search/code?q=…. Uses the account\'s installation token (or its admin token with use_admin_token=true). Destructive calls (DELETE…) only after the user explicitly agrees.',
            'schema' => S_obj([
                'account' => S_str('GitHub login.'),
                'method' => S_str('GET | POST | PUT | PATCH | DELETE', ['enum' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']]),
                'path' => S_str('Path starting with /, e.g. /repos/OWNER/REPO/branches'),
                'query' => ['type' => 'object', 'description' => 'Query string parameters.'],
                'body' => ['type' => 'object', 'description' => 'JSON body.'],
                'use_admin_token' => S_bool('Use the account admin token (PAT) instead of the App token.'),
            ], ['method', 'path']),
            'run' => function ($a, $ctx) {
                $acc = gh_account($a['account'] ?? null);
                $m = strtoupper((string)$a['method']);
                gh_access($acc, $m === 'GET' ? 'read' : 'full', $ctx);
                $path = '/' . ltrim((string)$a['path'], '/');
                if (preg_match('#^/repos/([^/]+)/([^/?]+)#', $path, $mm)) gh_repo($acc, $mm[1] . '/' . $mm[2]);
                if (preg_match('#^/(app|installation)(/|$)#', $path) && $path !== '/installation/repositories') throw new UserError('App-level endpoints are not available through this tool.');
                $r = gh_call($acc, $m, $path, isset($a['body']) ? (object)$a['body'] : null, is_array($a['query'] ?? null) ? $a['query'] : [], !empty($a['use_admin_token']));
                $json = json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($json !== false && strlen($json) > 200000) return ['status' => $r['status'], 'truncated' => true, 'data_json' => substr($json, 0, 200000)];
                return ['status' => $r['status'], 'data' => $r['data']];
            },
        ],

        /* ---------- AI notebook ---------- */
        [
            'name' => 'notebook_write', 'title' => 'Write to AI Notebook', 'access' => 'none', 'readOnly' => false,
            'description' => 'Adds an entry to the AI Notebook shown in the site dashboard — use it to keep daily/weekly summaries, reports, insights, plans, tasks and a log of what you did, so the user (and future you) can review it. body is Markdown. data can hold KPI tiles and charts: {"metrics":[{"label":"Views","value":1200,"delta":8.5}], "charts":[{"type":"line|bar|area|donut","title":"Views/day","labels":["11-01","11-02"],"series":[{"name":"Views","data":[100,140]}]}]}. Only write when the user asks for summaries/logging or has enabled it.',
            'schema' => S_obj([
                'channel' => S_str('Optional channel this entry is about (omit for general).'),
                'kind' => S_str('daily | weekly | monthly | report | insight | plan | task | log | note', ['enum' => NOTE_KINDS]),
                'title' => S_str('Short title.'),
                'body' => S_str('Markdown content.'),
                'data' => ['type' => 'object', 'description' => 'Optional metrics & charts (see description).'],
                'tags' => S_arr('Optional tags.'),
                'pinned' => S_bool('Pin to top.'),
                'period_start' => S_str('Optional YYYY-MM-DD the summary covers from.'),
                'period_end' => S_str('Optional YYYY-MM-DD to.'),
            ], ['kind', 'title']),
            'run' => function ($a, $ctx) {
                $chId = null;
                if (!empty($a['channel'])) {
                    $c = channel_resolve($a['channel']);
                    access_check($c, 'read', $ctx);
                    $chId = (int)$c['id'];
                }
                return note_create($a + ['channel_id' => $chId], !empty($ctx['admin']) ? 'user' : 'ai');
            },
        ],
        [
            'name' => 'notebook_read', 'title' => 'Read AI Notebook', 'access' => 'none', 'readOnly' => true,
            'description' => 'Reads AI Notebook entries (newest first, pinned on top). Filter by channel, kind, search text, since date. Read this to recall previous summaries and plans before writing new ones.',
            'schema' => S_obj([
                'channel' => S_str('Optional channel filter.'),
                'kind' => S_str('Optional kind filter.'),
                'search' => S_str('Text search.'),
                'since' => S_str('Only entries after this date (YYYY-MM-DD).'),
                'limit' => S_int('Default 20, max 200.'),
                'offset' => S_int('Pagination offset.'),
            ]),
            'run' => function ($a, $ctx) {
                $f = $a;
                if (!empty($a['channel'])) $f['channel_id'] = (int)channel_resolve($a['channel'])['id'];
                $f['limit'] = $a['limit'] ?? 20;
                return ['entries' => note_list($f)];
            },
        ],
        [
            'name' => 'notebook_update', 'title' => 'Edit / delete notebook entry', 'access' => 'none', 'readOnly' => false,
            'description' => 'Edits a notebook entry (title, body, append_body, kind, data, tags, pinned) or deletes it with delete=true.',
            'schema' => S_obj([
                'id' => S_int('Entry id.'),
                'title' => S_str('New title.'),
                'body' => S_str('Replace body.'),
                'append_body' => S_str('Append Markdown to the body.'),
                'kind' => S_str('New kind.'),
                'data' => ['type' => 'object', 'description' => 'Replace metrics/charts.'],
                'tags' => S_arr('Replace tags.'),
                'pinned' => S_bool('Pin / unpin.'),
                'delete' => S_bool('Delete the entry.'),
            ], ['id']),
            'run' => function ($a, $ctx) {
                $id = (int)($a['id'] ?? 0);
                if (!empty($a['delete'])) {
                    db_exec('DELETE FROM notebook WHERE id = ?', [$id]);
                    return ['ok' => true, 'deleted' => $id];
                }
                return note_update($id, $a);
            },
        ],
        [
            'name' => 'record_snapshot', 'title' => 'Record stats snapshot', 'access' => 'read', 'readOnly' => false,
            'description' => 'Fetches current subscriber/view/video counts for one channel (or all) and stores today\'s snapshot, which powers the growth charts in the dashboard. Returns recent snapshot history.',
            'schema' => S_obj(['channel' => S_str('Optional; omit for all channels.'), 'history_days' => S_int('How many days of history to return (default 30).')]),
            'run' => function ($a, $ctx) {
                $rows = !empty($a['channel']) ? [channel_resolve($a['channel'])] : db_all('SELECT * FROM channels ORDER BY id');
                $out = [];
                foreach ($rows as $c) {
                    if (empty($ctx['admin']) && $c['ai_access'] === 'none') continue;
                    try {
                        $yt = new YouTube($c);
                        $yt->syncChannel();
                        $hist = db_all('SELECT day, subscribers, views, videos FROM snapshots WHERE channel_id = ? ORDER BY day DESC LIMIT ' . max(1, min(365, (int)($a['history_days'] ?? 30))), [$c['id']]);
                        $out[] = ['channel' => channel_public($yt->ch), 'history' => array_reverse($hist)];
                    } catch (Throwable $e) {
                        $out[] = ['channel' => channel_public($c), 'error' => $e->getMessage()];
                    }
                }
                return ['snapshots' => $out];
            },
        ],
    ];
    return $tools;
}

function tool_find(string $name): ?array
{
    foreach (tools_catalog() as $t) if ($t['name'] === $name) return $t;
    return null;
}

function tool_run(string $name, array $args, array $ctx): array
{
    $t = tool_find($name);
    if (!$t) throw new UserError('Unknown tool: ' . $name);
    return ($t['run'])($args, $ctx);
}

function video_id_from(string $s): string
{
    $s = trim($s);
    if (preg_match('~(?:v=|youtu\.be/|shorts/|embed/|live/)([A-Za-z0-9_-]{11})~', $s, $m)) return $m[1];
    if (preg_match('~^[A-Za-z0-9_-]{11}$~', $s)) return $s;
    throw new UserError('Invalid video id: ' . $s);
}

function upload_meta_from(array $a): array
{
    $meta = [];
    foreach (['title', 'description', 'tags', 'category_id', 'privacy', 'publish_at', 'made_for_kids', 'default_language', 'notify_subscribers', 'contains_synthetic_media', 'thumbnail_url', 'playlist_id', 'thumbnail_base64'] as $k) {
        if (isset($a[$k]) && $a[$k] !== '') $meta[$k] = $a[$k];
    }
    return $meta;
}

/** Tools that are currently switched on (media sources can be disabled in the dashboard). */
function tools_enabled(): array
{
    return array_values(array_filter(tools_catalog(), function ($t) {
        if (!isset($t['enabled'])) return true;
        try { return (bool)($t['enabled'])(); } catch (Throwable $e) { return false; }
    }));
}

/** Wraps a media search result as MCP content: JSON text + optional numbered preview grid. */
function media_result_content(array $res, bool $withPreview): array
{
    if (!$withPreview || empty($res['results'])) return $res;
    $thumbs = array_map(fn($r) => $r['thumbnail'] ?? ($r['preview_url'] ?? null), $res['results']);
    $jpg = null;
    try { $jpg = media_composite($thumbs); } catch (Throwable $e) { $jpg = null; }
    $res['preview'] = $jpg ? 'The image below shows the results numbered 1..' . count($thumbs) . ' in the same order as "results".' : 'Preview grid unavailable (PHP GD extension missing) — use preview_image to view one result.';
    $content = [['type' => 'text', 'text' => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]];
    if ($jpg) $content[] = ['type' => 'image', 'data' => base64_encode($jpg), 'mimeType' => 'image/jpeg'];
    return ['__content' => $content];
}
