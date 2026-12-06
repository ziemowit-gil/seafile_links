<?php

declare(strict_types=1);

/**
 * Seafile links ("Z chmury")
 *
 * Adds a "From cloud" button to the compose screen. Files from Seafile can be
 * inserted into the message as share links or attached as regular attachments.
 * All Seafile API calls are proxied by this plugin: the API token never reaches
 * the browser.
 *
 * @license GPL-3.0-or-later
 */
class seafile_links extends rcube_plugin
{
    public $task = 'mail|settings';

    private const PREF_URL = 'seafile_user_url';
    private const PREF_TOKEN = 'seafile_user_token';
    private const REPO_ID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private rcmail $rc;

    public function init(): void
    {
        $this->rc = rcmail::get_instance();

        // defaults live in the get() calls; config.inc.php (optional) is loaded on top
        $this->load_config();
        $this->add_texts('localization/', $this->rc->task === 'mail' && $this->rc->action === 'compose');

        $this->register_action('plugin.seafile_auth', [$this, 'action_auth']);
        $this->register_action('plugin.seafile_browse', [$this, 'action_browse']);
        $this->register_action('plugin.seafile_share', [$this, 'action_share']);
        $this->register_action('plugin.seafile_attach', [$this, 'action_attach']);
        $this->register_action('plugin.seafile_upload', [$this, 'action_upload']);

        $this->add_hook('preferences_list', [$this, 'preferences_list']);
        $this->add_hook('preferences_save', [$this, 'preferences_save']);

        if ($this->rc->task === 'mail' && $this->rc->action === 'compose') {
            $this->compose_ui();
        }
    }

    // ---------------------------------------------------------------------
    // Compose screen
    // ---------------------------------------------------------------------

    private function compose_ui(): void
    {
        $this->include_stylesheet('assets/seafile_links.css');
        $this->include_script('assets/seafile_links.js');

        $this->add_button([
            'type' => 'link',
            'command' => 'plugin.seafile_links',
            'class' => 'button seafile-links disabled',
            'classact' => 'button seafile-links',
            'label' => 'fromcloud',
            'title' => 'fromcloud_title',
            'domain' => $this->ID,
            'innerclass' => 'inner',
            'aria-haspopup' => 'dialog',
        ], 'toolbar');

        $mode = (string) $this->rc->config->get('seafile_default_mode', 'link');

        $this->rc->output->set_env('seafile_links', [
            'configured' => $this->get_token() !== null && $this->get_url() !== null,
            'global_url' => $this->global_url() !== null,
            'has_url' => $this->get_url() !== null,
            'default_mode' => in_array($mode, ['link', 'attachment'], true) ? $mode : 'link',
            'default_expire' => max(0, (int) $this->rc->config->get('seafile_default_expire_days', 14)),
            'max_attachment' => $this->max_attachment_bytes(),
            'max_attachment_label' => $this->show_bytes($this->max_attachment_bytes()),
        ]);
    }

    // ---------------------------------------------------------------------
    // Settings → Preferences → Composing messages
    // ---------------------------------------------------------------------

    public function preferences_list(array $args): array
    {
        if (($args['section'] ?? '') !== 'compose') {
            return $args;
        }

        $this->add_texts('localization/');
        $dont_override = (array) $this->rc->config->get('dont_override', []);
        $options = [];

        if ($this->global_url() === null && !in_array(self::PREF_URL, $dont_override, true)) {
            $input = new html_inputfield([
                'name' => '_seafile_url',
                'id' => 'rcmfd_seafile_url',
                'type' => 'url',
                'size' => 40,
                'placeholder' => 'https://cloud.example.org',
                'autocomplete' => 'url',
            ]);
            $options['seafile_url'] = [
                'title' => html::label('rcmfd_seafile_url', rcube::Q($this->gettext('pref_url'))),
                'content' => $input->show((string) $this->rc->config->get(self::PREF_URL, '')),
            ];
        }

        if (!in_array(self::PREF_TOKEN, $dont_override, true)) {
            $has_token = $this->get_token() !== null;
            $input = new html_passwordfield([
                'name' => '_seafile_token',
                'id' => 'rcmfd_seafile_token',
                'size' => 40,
                'autocomplete' => 'off',
                'placeholder' => $has_token ? $this->gettext('pref_token_saved') : '',
                'aria-describedby' => 'rcmfd_seafile_token_hint',
            ]);
            $hint = html::div(['id' => 'rcmfd_seafile_token_hint', 'class' => 'form-text text-muted hint'],
                rcube::Q($this->gettext('pref_token_hint')));
            $options['seafile_token'] = [
                'title' => html::label('rcmfd_seafile_token', rcube::Q($this->gettext('pref_token'))),
                'content' => $input->show('') . $hint,
            ];

            if ($has_token) {
                $check = new html_checkbox(['name' => '_seafile_forget', 'id' => 'rcmfd_seafile_forget', 'value' => 1]);
                $options['seafile_forget'] = [
                    'title' => html::label('rcmfd_seafile_forget', rcube::Q($this->gettext('pref_forget'))),
                    'content' => $check->show(0),
                ];
            }
        }

        if ($options) {
            $args['blocks']['seafile_links'] = [
                'name' => rcube::Q($this->gettext('pref_section')),
                'options' => $options,
            ];
        }

        return $args;
    }

    public function preferences_save(array $args): array
    {
        if (($args['section'] ?? '') !== 'compose') {
            return $args;
        }

        $dont_override = (array) $this->rc->config->get('dont_override', []);

        if ($this->global_url() === null && !in_array(self::PREF_URL, $dont_override, true)) {
            $url = trim(rcube_utils::get_input_string('_seafile_url', rcube_utils::INPUT_POST));
            if ($url === '') {
                $args['prefs'][self::PREF_URL] = '';
            } elseif (($normalized = $this->normalize_url($url)) !== null) {
                $args['prefs'][self::PREF_URL] = $normalized;
            } else {
                $args['abort'] = true;
                $args['result'] = false;
                $args['message'] = $this->gettext('error_url');
                return $args;
            }
        }

        if (!in_array(self::PREF_TOKEN, $dont_override, true)) {
            $token = trim(rcube_utils::get_input_string('_seafile_token', rcube_utils::INPUT_POST, true));
            if (!empty($_POST['_seafile_forget'])) {
                $args['prefs'][self::PREF_TOKEN] = '';
            } elseif ($token !== '') {
                if (!preg_match('/^[A-Za-z0-9]{20,128}$/', $token)) {
                    $args['abort'] = true;
                    $args['result'] = false;
                    $args['message'] = $this->gettext('error_token_format');
                    return $args;
                }
                $args['prefs'][self::PREF_TOKEN] = $this->rc->encrypt($token);
            }
        }

        return $args;
    }

    // ---------------------------------------------------------------------
    // AJAX endpoints
    // ---------------------------------------------------------------------

    /** POST: username, password [, url] → stores API token (password is never stored). */
    public function action_auth(): void
    {
        $this->guard('POST');

        $username = trim(rcube_utils::get_input_string('username', rcube_utils::INPUT_POST, true));
        $password = rcube_utils::get_input_string('password', rcube_utils::INPUT_POST, true);
        $otp = trim(rcube_utils::get_input_string('otp', rcube_utils::INPUT_POST));
        $prefs = [];

        $base = $this->global_url();
        if ($base === null) {
            $given = trim(rcube_utils::get_input_string('url', rcube_utils::INPUT_POST));
            $base = $given !== '' ? $this->normalize_url($given) : $this->get_url();
            if ($base === null) {
                $this->json_error($this->gettext('error_url'), 422);
            }
            $prefs[self::PREF_URL] = $base;
        }

        if ($username === '' || $password === '') {
            $this->json_error($this->gettext('error_credentials_missing'), 422);
        }

        $headers = $otp !== '' ? ['X-SEAFILE-OTP: ' . preg_replace('/\D/', '', $otp)] : [];
        $res = $this->request('POST', $base . '/api2/auth-token/', [
            'form' => ['username' => $username, 'password' => $password],
            'headers' => $headers,
            'auth' => false,
        ]);
        unset($password);

        if ($res['status'] === 401 && stripos((string) ($res['headers']['x-seafile-otp'] ?? ''), 'required') !== false) {
            $this->json(['ok' => false, 'otp_required' => true, 'error' => $this->gettext('error_otp')], 401);
        }

        $token = is_array($res['data']) ? (string) ($res['data']['token'] ?? '') : '';
        if ($res['status'] !== 200 || $token === '') {
            $this->json_error($res['status'] === 0 ? $this->gettext('error_connect') : $this->gettext('error_login'), 401);
        }

        $prefs[self::PREF_TOKEN] = $this->rc->encrypt($token);
        $this->rc->user->save_prefs($prefs);

        $this->json(['ok' => true]);
    }

    /** GET: [repo_id, path] → libraries or directory entries. */
    public function action_browse(): void
    {
        $this->guard('GET');
        [$base, ] = $this->require_config();

        $repo_id = rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_GET);

        if ($repo_id === '') {
            $res = $this->api('GET', '/api2/repos/');
            if (!is_array($res['data'])) {
                $this->api_failed($res);
            }

            $repos = [];
            foreach ($res['data'] as $repo) {
                if (!is_array($repo) || empty($repo['id']) || isset($repos[$repo['id']])) {
                    continue;
                }
                $repos[$repo['id']] = [
                    'id' => (string) $repo['id'],
                    'name' => (string) ($repo['name'] ?? $repo['id']),
                    'size' => (int) ($repo['size'] ?? 0),
                    'mtime' => (int) ($repo['mtime'] ?? 0),
                    'encrypted' => !empty($repo['encrypted']),
                    'writable' => ($repo['permission'] ?? 'r') === 'rw',
                    'shared' => ($repo['type'] ?? 'repo') !== 'repo',
                ];
            }

            $repos = array_values($repos);
            usort($repos, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

            $this->json(['ok' => true, 'type' => 'repos', 'items' => $repos, 'server' => $base]);
        }

        $repo_id = $this->valid_repo_id($repo_id);
        $path = $this->valid_path(rcube_utils::get_input_string('path', rcube_utils::INPUT_GET, true) ?: '/');

        $res = $this->api('GET', '/api2/repos/' . $repo_id . '/dir/', ['p' => $path]);
        if (!is_array($res['data']) || !array_is_list($res['data'])) {
            $this->api_failed($res);
        }

        $items = [];
        foreach ($res['data'] as $entry) {
            if (!is_array($entry) || !isset($entry['name'])) {
                continue;
            }
            $items[] = [
                'type' => ($entry['type'] ?? '') === 'dir' ? 'dir' : 'file',
                'name' => (string) $entry['name'],
                'size' => (int) ($entry['size'] ?? 0),
                'mtime' => (int) ($entry['mtime'] ?? 0),
            ];
        }

        usort($items, static fn (array $a, array $b): int => [$a['type'] !== 'dir', mb_strtolower($a['name'])]
            <=> [$b['type'] !== 'dir', mb_strtolower($b['name'])]);

        $this->json(['ok' => true, 'type' => 'dir', 'repo_id' => $repo_id, 'path' => $path, 'items' => $items]);
    }

    /** POST: repo_id, path [, expire_days, password] → share link. */
    public function action_share(): void
    {
        $this->guard('POST');
        $this->require_config();

        $repo_id = $this->valid_repo_id(rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_POST));
        $path = $this->valid_path(rcube_utils::get_input_string('path', rcube_utils::INPUT_POST, true));
        $expire = (int) rcube_utils::get_input_string('expire_days', rcube_utils::INPUT_POST);
        $password = rcube_utils::get_input_string('password', rcube_utils::INPUT_POST, true);

        if ($expire < 0 || $expire > 3650) {
            $this->json_error($this->gettext('error_expire'), 422);
        }

        $form = ['repo_id' => $repo_id, 'path' => $path];
        if ($expire > 0) {
            $form['expire_days'] = (string) $expire;
        }
        if ($password !== '') {
            $form['password'] = $password;
        }

        $res = $this->api('POST', '/api/v2.1/share-links/', [], $form);
        $existing = false;

        if (in_array($res['status'], [400, 409], true)) {
            $detail = is_array($res['data']) ? (string) ($res['data']['error_msg'] ?? '') : '';
            $lookup = $this->api('GET', '/api/v2.1/share-links/', ['repo_id' => $repo_id, 'path' => $path]);
            $found = null;

            if (is_array($lookup['data'])) {
                foreach ($lookup['data'] as $link) {
                    if (is_array($link) && !empty($link['link']) && ($link['path'] ?? $path) === $path
                        && empty($link['is_expired'])
                    ) {
                        $found = $link;
                        break;
                    }
                }
            }

            if ($found === null) {
                $this->json_error($detail !== '' ? $detail : $this->gettext('error_share'), 422);
            }

            $res = ['status' => 200, 'data' => $found];
            $existing = true;
        }

        $link = is_array($res['data']) ? (string) ($res['data']['link'] ?? '') : '';
        if ($res['status'] !== 200 && $res['status'] !== 201 || !preg_match('#^https?://#i', $link)) {
            $this->api_failed($res, 'error_share');
        }

        $this->json([
            'ok' => true,
            'url' => $link,
            'name' => (string) ($res['data']['obj_name'] ?? basename($path)),
            'existing' => $existing,
            'password' => $existing ? !empty($res['data']['is_password_protected'] ?? $res['data']['password'] ?? false) : $password !== '',
            'expire_date' => $res['data']['expire_date'] ?? null,
        ]);
    }

    /** POST: _id (compose id), repo_id, path → attaches the file to the draft. */
    public function action_attach(): void
    {
        $this->guard('POST');
        $this->require_config();

        $compose_id = rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $session_key = 'compose_data_' . $compose_id;
        if ($compose_id === '' || empty($_SESSION[$session_key])) {
            $this->json_error($this->gettext('error_compose'), 400);
        }

        $repo_id = $this->valid_repo_id(rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_POST));
        $path = $this->valid_path(rcube_utils::get_input_string('path', rcube_utils::INPUT_POST, true));
        $name = $this->clean_filename(basename($path));
        if ($name === '' || $path === '/') {
            $this->json_error($this->gettext('error_path'), 422);
        }

        $limit = $this->attachment_limit($compose_id);
        if ($limit <= 0) {
            $this->json_error($this->size_error($this->max_attachment_bytes()), 413);
        }

        $detail = $this->api('GET', '/api2/repos/' . $repo_id . '/file/detail/', ['p' => $path]);
        if (is_array($detail['data']) && isset($detail['data']['size']) && (int) $detail['data']['size'] > $limit) {
            $this->json_error($this->size_error($limit), 413);
        }

        $res = $this->api('GET', '/api2/repos/' . $repo_id . '/file/', ['p' => $path, 'reuse' => '1']);
        $download = is_string($res['data']) ? $res['data'] : '';
        if ($res['status'] !== 200 || !preg_match('#^https?://#i', $download)) {
            $this->api_failed($res, 'error_download');
        }

        $tmp = rcube_utils::temp_filename('attmnt');
        $attachment = [];
        $error = null;
        $status = 200;

        $result = $this->download_to_file($download, $tmp, $limit);
        if ($result !== true) {
            [$error, $status] = $result === 'size' ? [$this->size_error($limit), 413] : [$this->gettext('error_download'), 502];
        } else {
            $attachment = [
                'path' => $tmp,
                'name' => $name,
                'size' => (int) filesize($tmp),
                'mimetype' => rcube_mime::file_content_type($tmp, $name),
                'group' => $compose_id,
            ];

            if (!$this->store_attachment($attachment, $session_key)) {
                [$error, $status] = [$this->gettext('error_attach'), 500];
            }
        }

        // json() exits, so clean up first; the storage backend may keep our file
        // (filesystem_attachments) or copy it elsewhere (database_attachments)
        if (is_file($tmp) && ($error !== null || ($attachment['path'] ?? null) !== $tmp)) {
            @unlink($tmp);
        }

        if ($error !== null) {
            $this->json_error($error, $status);
        }

        $this->json([
            'ok' => true,
            'id' => 'rcmfile' . $attachment['id'],
            'attachment' => [
                'html' => $this->attachment_html($attachment, $session_key),
                'name' => $attachment['name'],
                'mimetype' => $attachment['mimetype'],
                'classname' => rcube_utils::file2class($attachment['mimetype'], $attachment['name']),
                'complete' => true,
            ],
        ]);
    }

    /** POST multipart: repo_id, path, file → uploads to Seafile. */
    public function action_upload(): void
    {
        $this->guard('POST');
        $this->require_config();

        $repo_id = $this->valid_repo_id(rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_POST));
        $path = $this->valid_path(rcube_utils::get_input_string('path', rcube_utils::INPUT_POST, true) ?: '/');

        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || is_array($file['tmp_name'] ?? null) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) $file['tmp_name'])
        ) {
            $code = is_array($file) ? (int) ($file['error'] ?? 0) : 0;
            $msg = in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? $this->rc->gettext(['name' => 'filesizeerror', 'vars' => ['size' => $this->show_bytes(rcube_utils::max_upload_size())]])
                : $this->rc->gettext('fileuploaderror');
            $this->json_error($msg, 400);
        }

        $name = $this->clean_filename((string) $file['name']);
        if ($name === '') {
            $this->json_error($this->gettext('error_path'), 422);
        }

        $res = $this->api('GET', '/api2/repos/' . $repo_id . '/upload-link/', ['p' => $path]);
        $upload = is_string($res['data']) ? $res['data'] : '';
        if ($res['status'] !== 200 || !preg_match('#^https?://#i', $upload)) {
            $this->api_failed($res, 'error_upload');
        }

        $sep = str_contains($upload, '?') ? '&' : '?';
        $up = $this->request('POST', $upload . $sep . 'ret-json=1', [
            'multipart' => [
                'file' => new CURLFile((string) $file['tmp_name'], 'application/octet-stream', $name),
                'parent_dir' => $path,
                'replace' => '0',
            ],
            'timeout' => max(60, (int) $this->rc->config->get('seafile_timeout', 30)) * 4,
        ]);

        if ($up['status'] !== 200) {
            $this->api_failed($up, 'error_upload');
        }

        $stored = is_array($up['data']) && isset($up['data'][0]['name']) ? (string) $up['data'][0]['name'] : $name;
        $this->json(['ok' => true, 'name' => $stored]);
    }

    // ---------------------------------------------------------------------
    // Attachments (Roundcube 1.6 session storage and 1.7+ uploads table)
    // ---------------------------------------------------------------------

    private function store_attachment(array &$attachment, string $session_key): bool
    {
        if (method_exists($this->rc, 'insert_uploaded_file')) {
            return (bool) $this->rc->insert_uploaded_file($attachment, 'attachment_save');
        }

        $attachment = $this->rc->plugins->exec_hook('attachment_save', $attachment);
        if (empty($attachment['status']) || !empty($attachment['abort']) || empty($attachment['id'])) {
            return false;
        }

        unset($attachment['status'], $attachment['abort']);
        $this->rc->session->append($session_key . '.attachments', $attachment['id'], $attachment);

        return true;
    }

    /** @return list<array<string, mixed>> */
    private function current_attachments(string $compose_id): array
    {
        if (method_exists($this->rc, 'list_uploaded_files')) {
            return array_values((array) $this->rc->list_uploaded_files($compose_id));
        }

        return array_values((array) ($_SESSION['compose_data_' . $compose_id]['attachments'] ?? []));
    }

    /** Bytes that may still be attached: plugin limit and remaining max_message_size. */
    private function attachment_limit(string $compose_id): int
    {
        $limit = $this->max_attachment_bytes();
        $message_limit = (int) parse_bytes((string) $this->rc->config->get('max_message_size', ''));

        if ($message_limit > 0) {
            $used = 10 * 1024;
            foreach ($this->current_attachments($compose_id) as $att) {
                $used += (int) ($att['size'] ?? 0) * (($att['mimetype'] ?? '') === 'message/rfc822' ? 1 : 1.33);
            }
            $left = (int) floor(($message_limit - $used) / 1.33);
            $limit = $limit > 0 ? min($limit, $left) : $left;
        }

        return $limit;
    }

    private function attachment_html(array $attachment, string $session_key): string
    {
        $compose = $_SESSION[$session_key] ?? [];
        $id = (string) $attachment['id'];

        if (!empty($compose['deleteicon']) && is_file($compose['deleteicon'])) {
            $button = html::img(['src' => $compose['deleteicon'], 'alt' => $this->rc->gettext('delete')]);
        } elseif (!empty($compose['textbuttons'])) {
            $button = rcube::Q($this->rc->gettext('delete'));
        } else {
            $button = '';
        }

        $content_link = html::a([
            'href' => '#load',
            'class' => 'filename',
            'onclick' => sprintf("return %s.command('load-attachment','rcmfile%s', this, event)", rcmail_output::JS_OBJECT_NAME, $id),
        ], sprintf('<span class="attachment-name">%s</span><span class="attachment-size">(%s)</span>',
            rcube::Q($attachment['name']), $this->show_bytes((int) $attachment['size'])));

        $delete_link = html::a([
            'href' => '#delete',
            'onclick' => sprintf("return %s.command('remove-attachment','rcmfile%s', this, event)", rcmail_output::JS_OBJECT_NAME, $id),
            'title' => $this->rc->gettext('delete'),
            'class' => 'delete',
            'aria-label' => $this->rc->gettext('delete') . ' ' . $attachment['name'],
        ], $button);

        return ($compose['icon_pos'] ?? '') === 'left' ? $delete_link . $content_link : $content_link . $delete_link;
    }

    private function size_error(int $limit): string
    {
        return $this->gettext(['name' => 'error_size', 'vars' => ['size' => $this->show_bytes(max(0, $limit))]]);
    }

    // ---------------------------------------------------------------------
    // Seafile HTTP
    // ---------------------------------------------------------------------

    /**
     * @param array<string, string> $query
     * @param array<string, string>|null $form
     * @return array{status:int, data:mixed, headers:array<string,string>, error:string}
     */
    private function api(string $method, string $path, array $query = [], ?array $form = null): array
    {
        [$base, $token] = $this->require_config();
        $url = $base . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');

        $res = $this->request($method, $url, ['form' => $form, 'token' => $token]);

        if ($res['status'] === 401 || $res['status'] === 403 && $path === '/api2/repos/') {
            // token revoked or invalid: forget it so the dialog offers to log in again
            $this->rc->user->save_prefs([self::PREF_TOKEN => '']);
            $this->json(['ok' => false, 'auth_required' => true, 'error' => $this->gettext('error_token')], 401);
        }

        return $res;
    }

    /**
     * @param array{form?:array<string,string>|null, multipart?:array<string,mixed>, headers?:list<string>,
     *              token?:string|null, auth?:bool, timeout?:int} $opts
     * @return array{status:int, data:mixed, headers:array<string,string>, error:string}
     */
    private function request(string $method, string $url, array $opts = []): array
    {
        $headers = array_merge(['Accept: application/json'], $opts['headers'] ?? []);
        if (!empty($opts['token'])) {
            $headers[] = 'Authorization: Token ' . $opts['token'];
        }

        $response_headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, $this->curl_defaults($opts['timeout'] ?? null) + [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$response_headers): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $response_headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);

        if (isset($opts['multipart'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['multipart']);
        } elseif (!empty($opts['form'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opts['form'], '', '&'));
        }

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $body === false ? curl_error($ch) : '';

        if ($body === false) {
            rcube::raise_error(['code' => 600, 'file' => __FILE__, 'line' => __LINE__,
                'message' => 'seafile_links: cURL error: ' . $error . ' (' . $this->redact($url) . ')'], true, false);
            return ['status' => 0, 'data' => null, 'headers' => [], 'error' => $error];
        }

        $data = json_decode((string) $body, true);

        return [
            'status' => $status,
            'data' => json_last_error() === JSON_ERROR_NONE ? $data : null,
            'headers' => $response_headers,
            'error' => '',
        ];
    }

    /** Streams a file to disk. @return true|'size'|'error' */
    private function download_to_file(string $url, string $target, int $limit): bool|string
    {
        $fp = fopen($target, 'wb');
        if ($fp === false) {
            return 'error';
        }

        $written = 0;
        $too_big = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, $this->curl_defaults(max(120, (int) $this->rc->config->get('seafile_timeout', 30) * 4)) + [
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fp, &$written, &$too_big, $limit): int {
                $written += strlen($chunk);
                if ($limit > 0 && $written > $limit) {
                    $too_big = true;
                    return 0; // abort transfer
                }
                return (int) fwrite($fp, $chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        fclose($fp);

        if ($too_big) {
            return 'size';
        }
        if ($ok === false || $status !== 200) {
            rcube::raise_error(['code' => 600, 'file' => __FILE__, 'line' => __LINE__,
                'message' => "seafile_links: download failed (HTTP $status) $error"], true, false);
            return 'error';
        }

        return true;
    }

    /** @return array<int, mixed> */
    private function curl_defaults(?int $timeout = null): array
    {
        $verify = (bool) $this->rc->config->get('seafile_verify_ssl', true);

        return [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout ?? (int) $this->rc->config->get('seafile_timeout', 30),
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Roundcube-seafile_links/1.0',
        ];
    }

    // ---------------------------------------------------------------------
    // Config and validation helpers
    // ---------------------------------------------------------------------

    private function global_url(): ?string
    {
        $url = trim((string) $this->rc->config->get('seafile_url', ''));

        return $url !== '' ? $this->normalize_url($url, false) : null;
    }

    private function get_url(): ?string
    {
        if (($global = $this->global_url()) !== null) {
            return $global;
        }

        $url = trim((string) $this->rc->config->get(self::PREF_URL, ''));

        return $url !== '' ? $this->normalize_url($url) : null;
    }

    private function get_token(): ?string
    {
        $stored = (string) $this->rc->config->get(self::PREF_TOKEN, '');
        if ($stored === '') {
            return null;
        }

        $token = $this->rc->decrypt($stored);

        return is_string($token) && $token !== '' ? $token : null;
    }

    /** @return array{0:string, 1:string} */
    private function require_config(): array
    {
        $url = $this->get_url();
        $token = $this->get_token();

        if ($url === null || $token === null) {
            $this->json(['ok' => false, 'auth_required' => true, 'need_url' => $url === null,
                'error' => $this->gettext('error_not_configured')], 401);
        }

        return [$url, $token];
    }

    private function normalize_url(string $url, bool $check_hosts = true): ?string
    {
        $url = rtrim($url, '/');
        $parts = parse_url($url);

        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return null;
        }

        if (strtolower($parts['scheme']) === 'http' && !$this->rc->config->get('seafile_allow_http', false)) {
            return null;
        }

        $allowed = array_map('strtolower', (array) $this->rc->config->get('seafile_allowed_hosts', []));
        if ($check_hosts && $allowed && !in_array(strtolower($parts['host']), $allowed, true)) {
            return null;
        }

        return $url;
    }

    private function valid_repo_id(string $id): string
    {
        if (!preg_match(self::REPO_ID_RE, $id)) {
            $this->json_error($this->gettext('error_path'), 422);
        }

        return strtolower($id);
    }

    private function valid_path(string $path): string
    {
        $path = '/' . ltrim(str_replace('\\', '/', $path), '/');

        if (str_contains($path, "\0") || preg_match('#(^|/)\.\.?(/|$)#', $path) || mb_strlen($path) > 4096) {
            $this->json_error($this->gettext('error_path'), 422);
        }

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private function clean_filename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        return trim($name, " .") === '' ? '' : mb_substr($name, 0, 255);
    }

    private function max_attachment_bytes(): int
    {
        $size = (int) parse_bytes((string) $this->rc->config->get('seafile_max_attachment_size', '25M'));
        $message_limit = (int) parse_bytes((string) $this->rc->config->get('max_message_size', ''));
        if ($message_limit > 0) {
            $max = (int) floor($message_limit / 1.33);
            $size = $size > 0 ? min($size, $max) : $max;
        }

        return $size;
    }

    private function show_bytes(int $bytes): string
    {
        if (class_exists('rcmail_action') && method_exists('rcmail_action', 'show_bytes')) {
            return rcmail_action::show_bytes($bytes);
        }

        return $this->rc->show_bytes($bytes);
    }

    private function redact(string $url): string
    {
        return preg_replace('/\?.*$/', '?…', $url) ?? $url;
    }

    // ---------------------------------------------------------------------
    // Request guard and JSON output
    // ---------------------------------------------------------------------

    private function guard(string $method): void
    {
        if (empty($this->rc->user->ID)) {
            $this->json_error('Unauthorized', 401);
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
            $this->json_error('Method not allowed', 405);
        }

        if (!$this->rc->check_request($method === 'GET' ? rcube_utils::INPUT_GET : rcube_utils::INPUT_POST)) {
            $this->json_error($this->rc->gettext('invalidrequest'), 403);
        }
    }

    private function api_failed(array $res, string $label = 'error_api'): never
    {
        if ($res['status'] === 0) {
            $this->json_error($this->gettext('error_connect'), 502);
        }

        $detail = is_array($res['data']) ? (string) ($res['data']['error_msg'] ?? $res['data']['detail'] ?? '') : '';
        if ($res['status'] === 404) {
            $this->json_error($this->gettext('error_notfound'), 404);
        }

        $this->json_error($this->gettext($label) . ($detail !== '' ? ' (' . $detail . ')' : ''), 502);
    }

    private function json_error(string $message, int $status): never
    {
        $this->json(['ok' => false, 'error' => $message], $status);
    }

    private function json(array $data, int $status = 200): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
