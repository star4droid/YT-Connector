<?php
/**
 * GitHub integration for several accounts.
 *
 * Preferred path: a GitHub App (App ID + private key stored encrypted). The site
 * mints short-lived (1 hour) installation tokens scoped to specific repositories,
 * so the AI can run real git (clone / commit / push / merge / rebase …) in its own
 * sandbox. Optional per-account personal tokens (PAT) stay on the server and are
 * only used for admin API calls (e.g. creating repositories on personal accounts).
 */
declare(strict_types=1);

const GH_API = 'https://api.github.com';
const GH_UA = 'YT-Connector/1.0 (+https://github.com/star4droid/YT-Connector)';
const GH_SESSION_PERMS = ['contents', 'pull_requests', 'issues', 'actions', 'workflows', 'metadata', 'statuses', 'checks'];

/* ---------------- low level ---------------- */

function gh_request(string $method, string $path, ?string $auth, $body = null, array $query = [], array $extraHeaders = []): array
{
    $url = preg_match('#^https://#', $path) ? $path : GH_API . '/' . ltrim($path, '/');
    if ($query) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
    $headers = array_merge([
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: ' . GH_UA,
    ], $extraHeaders);
    if ($auth) $headers[] = 'Authorization: ' . $auth;
    $opts = ['headers' => $headers, 'timeout' => 60];
    if ($body !== null) $opts['json'] = $body;
    $r = http_request($method, $url, $opts);
    $data = $r['body'] !== '' ? json_decode($r['body'], true) : null;
    if ($r['status'] >= 400) {
        $msg = is_array($data) ? ($data['message'] ?? 'error') : substr($r['body'], 0, 200);
        if (is_array($data) && !empty($data['errors'])) {
            $msg .= ' — ' . json_encode($data['errors'], JSON_UNESCAPED_SLASHES);
        }
        if ($r['status'] === 404) $msg .= ' (not found, or the token has no access to it)';
        if ($r['status'] === 403 && ($r['headers']['x-ratelimit-remaining'] ?? '') === '0') $msg = 'GitHub rate limit reached, resets at ' . gmdate('H:i', (int)($r['headers']['x-ratelimit-reset'] ?? time())) . ' UTC';
        throw new UserError('GitHub ' . $r['status'] . ': ' . $msg);
    }
    return ['status' => $r['status'], 'data' => $data, 'headers' => $r['headers']];
}

function gh_b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/* ---------------- GitHub App ---------------- */

function gh_app_id(): ?string
{
    $v = trim((string)setting('gh_app_id', ''));
    return $v !== '' ? $v : null;
}

function gh_app_key(): ?string
{
    $enc = (string)setting('gh_app_key_enc', '');
    return $enc !== '' ? decrypt_str($enc) : null;
}

function gh_app_jwt(?string $appId = null, ?string $pem = null): string
{
    $appId = $appId ?: gh_app_id();
    $pem = $pem ?: gh_app_key();
    if (!$appId || !$pem) throw new UserError('The GitHub App is not configured yet (dashboard → GitHub).');
    $key = openssl_pkey_get_private($pem);
    if (!$key) throw new UserError('The GitHub App private key is not a valid PEM key.');
    $now = time();
    $head = gh_b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $payload = gh_b64url(json_encode(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => is_numeric($appId) ? (int)$appId : $appId]));
    $sig = '';
    if (!openssl_sign($head . '.' . $payload, $sig, $key, OPENSSL_ALGO_SHA256)) throw new UserError('Could not sign the GitHub App token.');
    return $head . '.' . $payload . '.' . gh_b64url($sig);
}

function gh_app_info(?string $appId = null, ?string $pem = null): array
{
    return gh_request('GET', '/app', 'Bearer ' . gh_app_jwt($appId, $pem))['data'];
}

/** Imports / refreshes every installation of the App as an account. */
function gh_sync_installations(): array
{
    $jwt = 'Bearer ' . gh_app_jwt();
    $list = gh_request('GET', '/app/installations', $jwt, null, ['per_page' => 100])['data'] ?? [];
    $seen = [];
    foreach ($list as $ins) {
        $acc = $ins['account'] ?? [];
        if (empty($acc['login'])) continue;
        $seen[] = (int)$ins['id'];
        $row = db_one('SELECT * FROM gh_accounts WHERE LOWER(login) = LOWER(?)', [$acc['login']]);
        $data = [
            'login' => $acc['login'],
            'gh_user_id' => (int)($acc['id'] ?? 0),
            'account_type' => $acc['type'] ?? 'User',
            'avatar' => $acc['avatar_url'] ?? null,
            'installation_id' => (int)$ins['id'],
            'perms_json' => json_encode($ins['permissions'] ?? []),
            'repo_selection' => $ins['repository_selection'] ?? 'all',
            'inst_token_enc' => null,
            'inst_token_exp' => 0,
            'updated_at' => time(),
        ];
        if ($row) db_update('gh_accounts', $data, 'id = ?', [$row['id']]);
        else db_insert('gh_accounts', $data + ['created_at' => time(), 'ai_access' => 'full', 'write_access' => 1]);
    }
    // installations that disappeared
    foreach (db_all('SELECT id, installation_id FROM gh_accounts WHERE installation_id IS NOT NULL AND installation_id > 0') as $r) {
        if (!in_array((int)$r['installation_id'], $seen, true)) {
            db_update('gh_accounts', ['installation_id' => null, 'perms_json' => null, 'inst_token_enc' => null, 'inst_token_exp' => 0, 'updated_at' => time()], 'id = ?', [$r['id']]);
        }
    }
    setting_set('gh_synced_at', (string)time());
    return db_all('SELECT * FROM gh_accounts ORDER BY login');
}

/* ---------------- accounts ---------------- */

function gh_account_public(array $a): array
{
    $perms = $a['perms_json'] ? json_decode($a['perms_json'], true) : [];
    return [
        'id' => (int)$a['id'],
        'login' => $a['login'],
        'type' => $a['account_type'],
        'avatar' => $a['avatar'],
        'via_app' => !empty($a['installation_id']),
        'installation_id' => $a['installation_id'] ? (int)$a['installation_id'] : null,
        'app_permissions' => $perms,
        'repo_selection' => $a['repo_selection'],
        'has_admin_token' => !empty($a['pat_enc']),
        'ai_access' => $a['ai_access'] ?: 'full',
        'write_access' => (bool)$a['write_access'],
        'commit_name' => $a['commit_name'] ?: $a['login'],
        'commit_email' => $a['commit_email'] ?: gh_noreply_email($a),
        'commit_name_custom' => $a['commit_name'],
        'commit_email_custom' => $a['commit_email'],
        'allowed_repos' => gh_allowed($a),
        'url' => 'https://github.com/' . $a['login'],
    ];
}

function gh_noreply_email(array $a): string
{
    return ($a['gh_user_id'] ? $a['gh_user_id'] . '+' : '') . $a['login'] . '@users.noreply.github.com';
}

function gh_allowed(array $a): array
{
    $raw = trim((string)$a['allowed_repos']);
    return $raw === '' ? [] : array_values(array_filter(array_map(fn($x) => strtolower(trim($x)), preg_split('/[\s,]+/', $raw))));
}

function gh_accounts_any(): bool
{
    try { return (bool)db_one('SELECT id FROM gh_accounts WHERE installation_id > 0 OR pat_enc IS NOT NULL LIMIT 1'); }
    catch (Throwable $e) { return false; }
}

function gh_account($ref): array
{
    $ref = trim((string)($ref ?? ''));
    if ($ref === '') {
        $all = db_all("SELECT * FROM gh_accounts WHERE (installation_id > 0 OR pat_enc IS NOT NULL) AND ai_access != 'none'");
        if (count($all) === 1) return $all[0];
        if (!$all) throw new UserError('No GitHub account is connected yet (dashboard → GitHub).');
        throw new UserError('Several GitHub accounts exist — pass "account" (login). Use github_accounts to see them.');
    }
    $row = ctype_digit($ref) ? db_one('SELECT * FROM gh_accounts WHERE id = ?', [(int)$ref]) : null;
    $row = $row ?: db_one('SELECT * FROM gh_accounts WHERE LOWER(login) = LOWER(?)', [ltrim($ref, '@')]);
    if (!$row) throw new UserError('GitHub account not found: ' . $ref);
    return $row;
}

/** Enforces the per-account AI access level. */
function gh_access(array $a, string $need, array $ctx): void
{
    if (!empty($ctx['admin'])) return;
    $have = $a['ai_access'] ?: 'full';
    if ($have === 'none') throw new UserError('AI access to GitHub account ' . $a['login'] . ' is disabled.');
    if ($need === 'full' && ($have !== 'full' || !(int)$a['write_access'])) {
        throw new UserError('GitHub account ' . $a['login'] . ' is read-only for AI. The owner can allow writing in the dashboard → GitHub.');
    }
}

/** Splits "repo" or "owner/repo" and checks the allow-list. Returns [owner, repo]. */
function gh_repo(array $a, string $repo): array
{
    $repo = trim(preg_replace('#^(https?://github\.com/)|\.git$#i', '', trim($repo)), '/');
    if ($repo === '') throw new UserError('repo is required');
    [$owner, $name] = strpos($repo, '/') !== false ? explode('/', $repo, 2) : [$a['login'], $repo];
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $owner) || !preg_match('/^[A-Za-z0-9_.-]+$/', $name)) throw new UserError('Invalid repository name: ' . $repo);
    $allowed = gh_allowed($a);
    if ($allowed && !in_array(strtolower($name), $allowed, true) && !in_array(strtolower($owner . '/' . $name), $allowed, true)) {
        throw new UserError('Repository ' . $owner . '/' . $name . ' is not in the allowed list of ' . $a['login'] . ' (dashboard → GitHub).');
    }
    return [$owner, $name];
}

/** Server-side auth header for an account (installation token preferred, PAT as fallback / for admin calls). */
function gh_auth(array $a, bool $preferPat = false): string
{
    if ($preferPat && !empty($a['pat_enc'])) return 'Bearer ' . decrypt_str($a['pat_enc']);
    if (!empty($a['installation_id'])) {
        if (!empty($a['inst_token_enc']) && (int)$a['inst_token_exp'] > time() + 300) return 'Bearer ' . decrypt_str($a['inst_token_enc']);
        $t = gh_request('POST', '/app/installations/' . (int)$a['installation_id'] . '/access_tokens', 'Bearer ' . gh_app_jwt())['data'];
        $exp = strtotime($t['expires_at']) ?: time() + 3000;
        db_update('gh_accounts', ['inst_token_enc' => encrypt_str($t['token']), 'inst_token_exp' => $exp], 'id = ?', [$a['id']]);
        return 'Bearer ' . $t['token'];
    }
    if (!empty($a['pat_enc'])) return 'Bearer ' . decrypt_str($a['pat_enc']);
    throw new UserError('Account ' . $a['login'] . ' has neither the GitHub App installed nor an admin token.');
}

function gh_call(array $a, string $method, string $path, $body = null, array $query = [], bool $preferPat = false): array
{
    return gh_request($method, $path, gh_auth($a, $preferPat), $body, $query);
}

/* ---------------- sessions (short-lived tokens for git in the AI sandbox) ---------------- */

/** Creates a 1-hour installation token limited to the given repositories. */
function gh_session(array $a, array $repos, bool $write, bool $allRepos = false): array
{
    if (empty($a['installation_id'])) {
        throw new UserError('Account ' . $a['login'] . ' does not have the GitHub App installed, so no short-lived token can be issued. Install the App on this account (dashboard → GitHub), or use the github_* API tools.');
    }
    $names = [];
    foreach ($repos as $r) {
        [$owner, $name] = gh_repo($a, (string)$r);
        if (strcasecmp($owner, $a['login']) !== 0) throw new UserError('Repository ' . $owner . '/' . $name . ' does not belong to ' . $a['login'] . '. Use the account that owns it.');
        $names[] = $name;
    }
    $names = array_values(array_unique($names));
    if (!$names && !$allRepos) throw new UserError('Pass the repositories you need (repos), or all_repos=true.');
    if ($allRepos && gh_allowed($a)) $names = array_values(array_unique(array_merge($names, array_map(fn($x) => basename($x), gh_allowed($a)))));
    if (count($names) > 500) throw new UserError('Too many repositories.');

    $inst = $a['perms_json'] ? json_decode($a['perms_json'], true) : [];
    $perms = [];
    foreach (GH_SESSION_PERMS as $p) {
        if (!isset($inst[$p])) continue;
        $perms[$p] = ($write && $inst[$p] === 'write') ? 'write' : 'read';
    }
    if (!$perms) $perms = ['contents' => $write ? 'write' : 'read', 'metadata' => 'read'];
    $body = ['permissions' => $perms];
    if ($names) $body['repositories'] = $names;
    $t = gh_request('POST', '/app/installations/' . (int)$a['installation_id'] . '/access_tokens', 'Bearer ' . gh_app_jwt(), $body)['data'];
    $exp = strtotime($t['expires_at']) ?: time() + 3600;
    $sid = db_insert('gh_tokens', [
        'account_id' => (int)$a['id'],
        'repos' => $names ? implode(',', $names) : '*',
        'permission' => $write ? 'write' : 'read',
        'token_enc' => encrypt_str($t['token']),
        'expires_at' => $exp,
        'created_at' => time(),
    ]);
    if (mt_rand(1, 20) === 1) db_exec('DELETE FROM gh_tokens WHERE expires_at < ?', [time() - 86400 * 30]);
    $tok = $t['token'];
    $pub = gh_account_public($a);
    $clone = [];
    foreach ($names ?: ['REPO'] as $n) {
        $clone[] = 'git clone --depth 1 https://x-access-token:' . $tok . '@github.com/' . $a['login'] . '/' . $n . '.git';
    }
    return [
        'session_id' => $sid,
        'account' => $a['login'],
        'token' => $tok,
        'expires_at' => gmdate('c', $exp),
        'minutes_left' => (int)floor(($exp - time()) / 60),
        'permissions' => $t['permissions'] ?? $perms,
        'repositories' => $names ?: 'all repositories of the installation',
        'setup' => [
            'git config --global user.name ' . escapeshellarg($pub['commit_name']),
            'git config --global user.email ' . escapeshellarg($pub['commit_email']),
        ],
        'clone' => $clone,
        'tips' => [
            'Shallow clone is fastest. More history: git fetch --deepen=100 (or --unshallow).',
            'Another branch: git fetch origin BRANCH --depth 1 && git checkout BRANCH',
            'All git commands work (commit, push, pull, merge, rebase, cherry-pick, tag, push --force-with-lease…). Branch protection rules set on GitHub still apply.',
            'REST API with the same token: curl -H "Authorization: Bearer TOKEN" https://api.github.com/repos/' . $a['login'] . '/REPO/…',
            'Token expires in ~1 hour. To continue later call github_session again and run: git remote set-url origin https://x-access-token:NEW_TOKEN@github.com/' . $a['login'] . '/REPO.git',
            'When finished, call github_end_session to revoke the token right away.',
        ],
    ];
}

function gh_revoke_session(array $row): void
{
    if ((int)$row['revoked'] === 1 || (int)$row['expires_at'] < time()) {
        db_update('gh_tokens', ['revoked' => 1, 'token_enc' => null], 'id = ?', [$row['id']]);
        return;
    }
    $tok = decrypt_str($row['token_enc']);
    if ($tok) {
        try { gh_request('DELETE', '/installation/token', 'Bearer ' . $tok); } catch (Throwable $e) { /* already invalid */ }
    }
    db_update('gh_tokens', ['revoked' => 1, 'token_enc' => null], 'id = ?', [$row['id']]);
}

function gh_sessions_active(): array
{
    $rows = db_all('SELECT t.*, a.login FROM gh_tokens t LEFT JOIN gh_accounts a ON a.id = t.account_id WHERE t.revoked = 0 AND t.expires_at > ? ORDER BY t.id DESC', [time()]);
    return array_map(fn($r) => [
        'session_id' => (int)$r['id'],
        'account' => $r['login'],
        'repos' => $r['repos'],
        'permission' => $r['permission'],
        'expires_at' => (int)$r['expires_at'],
        'created_at' => (int)$r['created_at'],
    ], $rows);
}

/* ---------------- commits through the API (no clone needed) ---------------- */

/**
 * One commit with many file changes via the Git Data API.
 * $changes: [{path, content?|base64?|delete?:true}]
 */
function gh_commit_files(array $a, string $owner, string $repo, string $branch, string $message, array $changes, ?string $fromBranch = null): array
{
    if (!$changes) throw new UserError('changes is empty');
    if (count($changes) > 300) throw new UserError('Too many files for one API commit — use github_session and git instead.');
    $base = "/repos/$owner/$repo";
    $created = false;
    try {
        $ref = gh_call($a, 'GET', "$base/git/ref/heads/" . rawurlencode($branch))['data'];
        $parent = $ref['object']['sha'];
    } catch (UserError $e) {
        if (strpos($e->getMessage(), '404') === false) throw $e;
        $from = $fromBranch ?: (gh_call($a, 'GET', $base)['data']['default_branch'] ?? 'main');
        $parent = gh_call($a, 'GET', "$base/git/ref/heads/" . rawurlencode($from))['data']['object']['sha'];
        $created = true;
    }
    $baseTree = gh_call($a, 'GET', "$base/git/commits/$parent")['data']['tree']['sha'];
    $tree = [];
    foreach ($changes as $c) {
        $path = ltrim((string)($c['path'] ?? ''), '/');
        if ($path === '' || strpos($path, '..') !== false) throw new UserError('Invalid path: ' . $path);
        if (!empty($c['delete'])) {
            $tree[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
            continue;
        }
        if (isset($c['base64'])) {
            $blob = gh_call($a, 'POST', "$base/git/blobs", ['content' => preg_replace('/\s+/', '', (string)$c['base64']), 'encoding' => 'base64'])['data'];
            $tree[] = ['path' => $path, 'mode' => !empty($c['executable']) ? '100755' : '100644', 'type' => 'blob', 'sha' => $blob['sha']];
        } else {
            $tree[] = ['path' => $path, 'mode' => !empty($c['executable']) ? '100755' : '100644', 'type' => 'blob', 'content' => (string)($c['content'] ?? '')];
        }
    }
    $newTree = gh_call($a, 'POST', "$base/git/trees", ['base_tree' => $baseTree, 'tree' => $tree])['data']['sha'];
    $pub = gh_account_public($a);
    $who = ['name' => $pub['commit_name'], 'email' => $pub['commit_email'], 'date' => gmdate('c')];
    $commit = gh_call($a, 'POST', "$base/git/commits", ['message' => $message, 'tree' => $newTree, 'parents' => [$parent], 'author' => $who, 'committer' => $who])['data'];
    if ($created) gh_call($a, 'POST', "$base/git/refs", ['ref' => 'refs/heads/' . $branch, 'sha' => $commit['sha']]);
    else gh_call($a, 'PATCH', "$base/git/refs/heads/" . rawurlencode($branch), ['sha' => $commit['sha'], 'force' => false]);
    return [
        'ok' => true,
        'commit' => $commit['sha'],
        'branch' => $branch,
        'branch_created' => $created,
        'files' => count($changes),
        'url' => "https://github.com/$owner/$repo/commit/" . $commit['sha'],
    ];
}
