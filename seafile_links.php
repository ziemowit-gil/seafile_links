<?php

declare(strict_types=1);

/**
 * Cloud files in compose ("Z chmury"): Nextcloud and Seafile
 *
 * Adds a "From cloud" button to the compose screen. Files from Nextcloud
 * (WebDAV + OCS shares) and Seafile (REST API) can be inserted into the
 * message as share links or attached as regular attachments. All cloud calls
 * are proxied by this plugin: tokens and app passwords never reach the browser.
 *
 * @license GPL-3.0-or-later
 */
class seafile_links extends rcube_plugin
{
    public $task = 'mail|settings';

    private const PREF_URL = 'seafile_user_url';
    private const PREF_TOKEN = 'seafile_user_token';
    private const PREF_NC_OWN = 'seafile_nc_login';
    private const REPO_ID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const FLOW_TTL = 600;

    private rcmail $rc;

    public function init(): void
    {
        $this->rc = rcmail::get_instance();

        // defaults live in the get() calls; config.inc.php (optional) is loaded on top
        $this->load_config();
        $this->add_texts('localization/', $this->rc->task === 'mail' && $this->rc->action === 'compose');

        $this->register_action('plugin.seafile_auth', [$this, 'action_auth']);
        $this->register_action('plugin.seafile_browse', [$this, 'action_browse']);
        $this->register_action('plugin.seafile_logout', [$this, 'action_logout']);
        $this->register_action('plugin.seafile_share', [$this, 'action_share']);
        $this->register_action('plugin.seafile_attach', [$this, 'action_attach']);
        $this->register_action('plugin.seafile_upload', [$this, 'action_upload']);
        $this->register_action('plugin.seafile_nc_connect', [$this, 'action_nc_connect']);
        $this->register_action('plugin.seafile_nc_poll', [$this, 'action_nc_poll']);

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
        $sources = $this->sources();
        if (!$sources) {
            return;
        }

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

        $env = [];
        foreach ($sources as $id) {
            if ($id === 'nextcloud') {
                $env[] = [
                    'id' => 'nextcloud',
                    'label' => $this->source_label('nextcloud'),
                    'configured' => $this->nc_creds() !== null,
                ];
            } else {
                $env[] = [
                    'id' => 'seafile',
                    'label' => $this->source_label('seafile'),
                    'configured' => $this->get_token() !== null && $this->get_url() !== null,
                    'global_url' => $this->global_url() !== null,
                    'has_url' => $this->get_url() !== null,
                ];
            }
        }

        $mode = (string) $this->rc->config->get('seafile_default_mode', 'link');

        $this->rc->output->set_env('seafile_links', [
            'sources' => $env,
            'default_mode' => in_array($mode, ['link', 'attachment'], true) ? $mode : 'link',
            'default_expire' => max(0, (int) $this->rc->config->get('seafile_default_expire_days', 14)),
            'max_attachment' => $this->max_attachment_bytes(),
            'max_attachment_label' => $this->show_bytes($this->max_attachment_bytes()),
        ]);
    }

    /** Enabled sources in display order. @return list<string> */
    private function sources(): array
    {
        $out = [];
        foreach ((array) $this->rc->config->get('seafile_sources', ['seafile']) as $id) {
            if ($id === 'nextcloud' && $this->nc_url() === null) {
                continue;
            }
            if (in_array($id, ['nextcloud', 'seafile'], true) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private function source_label(string $id): string
    {
        $label = trim((string) $this->rc->config->get($id === 'nextcloud' ? 'seafile_nextcloud_label' : 'seafile_label', ''));

        return $label !== '' ? $label : ($id === 'nextcloud' ? 'Nextcloud' : 'Seafile');
    }

    private function input_source(int $mode): string
    {
        $source = rcube_utils::get_input_string('source', $mode) ?: 'seafile';
        if (!in_array($source, $this->sources(), true)) {
            $this->json_error($this->gettext('error_source'), 400);
        }

        return $source;
    }

    // ---------------------------------------------------------------------
    // Settings → Preferences → Composing messages (Seafile account)
    // ---------------------------------------------------------------------

    public function preferences_list(array $args): array
    {
        if (($args['section'] ?? '') !== 'compose' || !in_array('seafile', $this->sources(), true)) {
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
                'name' => rcube::Q($this->gettext(['name' => 'pref_section', 'vars' => ['name' => $this->source_label('seafile')]])),
                'options' => $options,
            ];
        }

        return $args;
    }

    public function preferences_save(array $args): array
    {
        if (($args['section'] ?? '') !== 'compose' || !in_array('seafile', $this->sources(), true)) {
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

    /** Seafile login. POST: username, password [, url, otp] → stores API token (password is never stored). */
    public function action_auth(): void
    {
        $this->guard('POST');
        if (!in_array('seafile', $this->sources(), true)) {
            $this->json_error($this->gettext('error_source'), 400);
        }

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
        unset($_SESSION['seafile_account']);

        $this->json(['ok' => true]);
    }

    /** GET: source [, repo_id, path] → libraries or directory entries. */
    public function action_browse(): void
    {
        $this->guard('GET');
        $source = $this->input_source(rcube_utils::INPUT_GET);
        $path = $this->valid_path(rcube_utils::get_input_string('path', rcube_utils::INPUT_GET, true) ?: '/');

        if ($source === 'nextcloud') {
            $this->json(['ok' => true, 'type' => 'dir', 'path' => $path, 'items' => $this->nc_list($path)]);
        }

        $repo_id = rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_GET);
        if ($repo_id === '') {
            $this->json(['ok' => true, 'type' => 'repos', 'items' => $this->sf_repos(), 'account' => $this->sf_account()]);
        }

        $repo_id = $this->valid_repo_id($repo_id);
        $this->json(['ok' => true, 'type' => 'dir', 'repo_id' => $repo_id, 'path' => $path, 'items' => $this->sf_list($repo_id, $path)]);
    }

    /** POST: forgets the Seafile token, so the dialog offers to log in with another account. */
    public function action_logout(): void
    {
        $this->guard('POST');
        $this->rc->user->save_prefs([self::PREF_TOKEN => '']);
        unset($_SESSION['seafile_account']);
        $this->json(['ok' => true]);
    }

    /** POST: source, [repo_id,] path [, expire_days, password] → share link. */
    public function action_share(): void
    {
        $this->guard('POST');
        $source = $this->input_source(rcube_utils::INPUT_POST);
        $path = $this->valid_path(rcube_utils::get_input_string('path', rcube_utils::INPUT_POST, true));
        $expire = (int) rcube_utils::get_input_string('expire_days', rcube_utils::INPUT_POST);
        $password = rcube_utils::get_input_string('password', rcube_utils::INPUT_POST, true);

        if ($expire < 0 || $expire > 3650) {
            $this->json_error($this->gettext('error_expire'), 422);
        }

        if ($source === 'nextcloud') {
            $this->json(['ok' => true] + $this->nc_share($path, $expire, $password));
        }

        $repo_id = $this->valid_repo_id(rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_POST));
        $this->json(['ok' => true] + $this->sf_share($repo_id, $path, $expire, $password));
    }

    /** POST: source, _id (compose id), [repo_id,] path → attaches the file to the draft. */
    public function action_attach(): void
    {
        $this->guard('POST');
        $source = $this->input_source(rcube_utils::INPUT_POST);

        $compose_id = rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $session_key = 'compose_data_' . $compose_id;
        if ($compose_id === '' || empty($_SESSION[$session_key])) {
            $this->json_error($this->gettext('error_compose'), 400);
        }

        $path = $this->valid_path(rcube_utils::get_input_string('path', rcube_utils::INPUT_POST, true));
        $name = $this->clean_filename($this->base_name($path));
        if ($name === '' || $path === '/') {
            $this->json_error($this->gettext('error_path'), 422);
        }

        $limit = $this->attachment_limit($compose_id);
        if ($limit <= 0) {
            $this->json_error($this->size_error($this->max_attachment_bytes()), 413);
        }

        if ($source === 'nextcloud') {
            [$base, $user, $pass] = $this->nc_require();
            $download = $this->nc_dav_url($base, $user, $path);
            $auth = $user . ':' . $pass;
        } else {
            $repo_id = $this->valid_repo_id(rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_POST));
            $detail = $this->sf_api('GET', '/api2/repos/' . $repo_id . '/file/detail/', ['p' => $path]);
            if (is_array($detail['data']) && isset($detail['data']['size']) && (int) $detail['data']['size'] > $limit) {
                $this->json_error($this->size_error($limit), 413);
            }

            $res = $this->sf_api('GET', '/api2/repos/' . $repo_id . '/file/', ['p' => $path, 'reuse' => '1']);
            $download = is_string($res['data']) ? $res['data'] : '';
            if ($res['status'] !== 200 || !preg_match('#^https?://#i', $download)) {
                $this->api_failed($res, 'error_download');
            }
            $auth = null;
        }

        $tmp = rcube_utils::temp_filename('attmnt');
        $attachment = [];
        $error = null;
        $status = 200;

        $result = $this->download_to_file($download, $tmp, $limit, $auth);
        if ($result !== true) {
            [$error, $status] = match ($result) {
                'size' => [$this->size_error($limit), 413],
                'auth' => [$this->gettext('error_nc_auth'), 401],
                'notfound' => [$this->gettext('error_notfound'), 404],
                default => [$this->gettext('error_download'), 502],
            };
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
            if ($status === 401) {
                $this->json(['ok' => false, 'auth_required' => true, 'error' => $error], 401);
            }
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

    /** POST multipart: source, [repo_id,] path, file → uploads to the cloud folder. */
    public function action_upload(): void
    {
        $this->guard('POST');
        $source = $this->input_source(rcube_utils::INPUT_POST);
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

        if ($source === 'nextcloud') {
            $this->json(['ok' => true, 'name' => $this->nc_upload($path, $name, (string) $file['tmp_name'])]);
        }

        $repo_id = $this->valid_repo_id(rcube_utils::get_input_string('repo_id', rcube_utils::INPUT_POST));
        $this->json(['ok' => true, 'name' => $this->sf_upload($repo_id, $path, $name, (string) $file['tmp_name'])]);
    }

    /** POST: starts Nextcloud Login Flow v2, returns the login page URL. */
    public function action_nc_connect(): void
    {
        $this->guard('POST');
        $base = $this->nc_url();
        if ($base === null || !in_array('nextcloud', $this->sources(), true)) {
            $this->json_error($this->gettext('error_source'), 400);
        }

        $res = $this->request('POST', $base . '/index.php/login/v2', ['headers' => ['User-Agent: ' . $this->nc_app_name()]]);
        $data = is_array($res['data']) ? $res['data'] : [];
        $login = (string) ($data['login'] ?? '');
        $endpoint = (string) ($data['poll']['endpoint'] ?? '');
        $token = (string) ($data['poll']['token'] ?? '');

        if ($res['status'] !== 200 || !preg_match('#^https://#i', $login) || $token === ''
            || !str_starts_with($endpoint, $base . '/')
        ) {
            $this->json_error($this->gettext('error_nc_connect'), 502);
        }

        $_SESSION['seafile_links_flow'] = ['endpoint' => $endpoint, 'token' => $token, 'until' => time() + self::FLOW_TTL];

        $this->json(['ok' => true, 'url' => $login]);
    }

    /** POST: polls Login Flow v2. status: wait | done | expired. */
    public function action_nc_poll(): void
    {
        $this->guard('POST');
        $flow = $_SESSION['seafile_links_flow'] ?? null;
        $base = $this->nc_url();

        if (!is_array($flow) || $base === null || $flow['until'] < time() || !str_starts_with((string) $flow['endpoint'], $base . '/')) {
            unset($_SESSION['seafile_links_flow']);
            $this->json(['ok' => true, 'status' => 'expired']);
        }

        $res = $this->request('POST', $flow['endpoint'], ['form' => ['token' => $flow['token']]]);
        $data = is_array($res['data']) ? $res['data'] : [];

        if ($res['status'] === 200 && !empty($data['loginName']) && !empty($data['appPassword'])) {
            $this->nc_save_login((string) $data['loginName'], (string) $data['appPassword'], (string) ($data['server'] ?? $base));
            unset($_SESSION['seafile_links_flow']);
            $this->json(['ok' => true, 'status' => 'done']);
        }

        if ($res['status'] === 404) {
            $this->json(['ok' => true, 'status' => 'wait']);
        }

        $this->json_error($this->gettext('error_nc_connect'), 502);
    }

    // ---------------------------------------------------------------------
    // Nextcloud
    // ---------------------------------------------------------------------

    private function nc_url(): ?string
    {
        $url = trim((string) $this->rc->config->get('seafile_nextcloud_url', ''));

        return $url !== '' ? $this->normalize_url($url, false) : null;
    }

    private function nc_app_name(): string
    {
        $name = trim((string) $this->rc->config->get('seafile_nextcloud_app_name', ''));

        return $name !== '' ? $name : 'Roundcube (' . ($_SERVER['HTTP_HOST'] ?? 'webmail') . ')';
    }

    /**
     * Login from the shared preference (nextcloud_attachments / feer_cloud_save format:
     * ['loginName' => …, 'appPassword' => …]) or from this plugin's encrypted preference.
     *
     * @return array{0:string, 1:string, 2:string}|null [base, user, app password]
     */
    private function nc_creds(): ?array
    {
        $base = $this->nc_url();
        if ($base === null) {
            return null;
        }

        $pref = trim((string) $this->rc->config->get('seafile_nextcloud_login_pref', 'nextcloud_login'));
        if ($pref !== '') {
            $login = (array) ($this->rc->user->get_prefs()[$pref] ?? []);
        } else {
            $raw = (string) $this->rc->config->get(self::PREF_NC_OWN, '');
            $login = $raw !== '' ? (array) json_decode((string) $this->rc->decrypt($raw), true) : [];
        }

        $user = (string) ($login['loginName'] ?? '');
        $pass = (string) ($login['appPassword'] ?? '');

        return $user !== '' && $pass !== '' ? [$base, $user, $pass] : null;
    }

    private function nc_save_login(string $user, string $pass, string $server): void
    {
        $pref = trim((string) $this->rc->config->get('seafile_nextcloud_login_pref', 'nextcloud_login'));
        $login = ['server' => $server, 'loginName' => $user, 'appPassword' => $pass];

        if ($pref !== '') {
            $this->rc->user->save_prefs([$pref => $login]);
            // nextcloud_attachments caches the connection state in the session
            unset($_SESSION['plugins']['nextcloud_attachments']);
        } else {
            $this->rc->user->save_prefs([self::PREF_NC_OWN => $this->rc->encrypt(json_encode($login))]);
        }
    }

    /** @return array{0:string, 1:string, 2:string} */
    private function nc_require(): array
    {
        $creds = $this->nc_creds();
        if ($creds === null) {
            $this->json(['ok' => false, 'auth_required' => true, 'error' => $this->gettext('error_nc_not_connected')], 401);
        }

        return $creds;
    }

    private function nc_dav_url(string $base, string $user, string $path): string
    {
        return $base . '/remote.php/dav/files/' . rawurlencode($user) . $this->enc_path($path);
    }

    /** @return array{status:int, data:mixed, headers:array<string,string>, error:string, body:string} */
    private function nc_request(string $method, string $url, array $opts = []): array
    {
        [, $user, $pass] = $this->nc_require();
        $res = $this->request($method, $url, $opts + ['userpwd' => $user . ':' . $pass]);

        if ($res['status'] === 401) {
            $this->json(['ok' => false, 'auth_required' => true, 'error' => $this->gettext('error_nc_auth')], 401);
        }

        return $res;
    }

    /** @return list<array{type:string, name:string, size:int, mtime:int}> */
    private function nc_list(string $path): array
    {
        [$base, $user] = $this->nc_require();
        $url = $this->nc_dav_url($base, $user, $path) . ($path === '/' ? '' : '/');
        $body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/>'
            . '<d:getcontentlength/><d:getlastmodified/></d:prop></d:propfind>';

        $res = $this->nc_request('PROPFIND', $url, [
            'body' => $body,
            'headers' => ['Depth: 1', 'Content-Type: application/xml; charset=utf-8'],
        ]);

        if ($res['status'] === 404) {
            $this->json_error($this->gettext('error_notfound'), 404);
        }
        if ($res['status'] !== 207) {
            $this->api_failed($res);
        }

        $doc = new DOMDocument();
        if (!@$doc->loadXML($res['body'], LIBXML_NONET)) {
            $this->api_failed($res);
        }

        $xp = new DOMXPath($doc);
        $xp->registerNamespace('d', 'DAV:');
        $self = rtrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
        $items = [];

        foreach ($xp->query('//d:response') as $response) {
            $href = (string) $xp->evaluate('string(d:href)', $response);
            $href = rtrim(rawurldecode((string) (parse_url($href, PHP_URL_PATH) ?? $href)), '/');
            if ($href === '' || $href === $self) {
                continue;
            }

            $is_dir = $xp->query('.//d:resourcetype/d:collection', $response)->length > 0;
            $items[] = [
                'type' => $is_dir ? 'dir' : 'file',
                'name' => $this->base_name($href),
                'size' => (int) $xp->evaluate('string(.//d:getcontentlength)', $response),
                'mtime' => strtotime((string) $xp->evaluate('string(.//d:getlastmodified)', $response)) ?: 0,
            ];
        }

        return $this->sort_items($items);
    }

    /** @return array<string, mixed> */
    private function nc_share(string $path, int $expire, string $password): array
    {
        if ($path === '/') {
            $this->json_error($this->gettext('error_path'), 422);
        }

        [$base] = $this->nc_require();
        $form = ['path' => $path, 'shareType' => '3', 'permissions' => '1'];
        if ($password !== '') {
            $form['password'] = $password;
        }
        if ($expire > 0) {
            $form['expireDate'] = (new DateTimeImmutable('today'))->modify('+' . $expire . ' days')->format('Y-m-d');
        }

        $res = $this->nc_request('POST', $base . '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', [
            'form' => $form,
            'headers' => ['OCS-APIRequest: true'],
        ]);

        $ocs = is_array($res['data']) ? (array) ($res['data']['ocs'] ?? []) : [];
        $url = (string) ($ocs['data']['url'] ?? '');

        if ($res['status'] !== 200 || !preg_match('#^https?://#i', $url)) {
            $message = trim((string) ($ocs['meta']['message'] ?? ''));
            if ($res['status'] === 404) {
                $this->json_error($this->gettext('error_notfound'), 404);
            }
            $this->json_error($this->gettext('error_share') . ($message !== '' ? ' (' . $message . ')' : ''), 422);
        }

        $expiration = (string) ($ocs['data']['expiration'] ?? '');

        return [
            'url' => $url,
            'name' => $this->base_name($path),
            'existing' => false,
            'password' => $password !== '',
            'expire_date' => $expiration !== '' ? substr($expiration, 0, 10) : null,
        ];
    }

    private function nc_upload(string $path, string $name, string $tmp): string
    {
        [$base, $user] = $this->nc_require();

        // do not overwrite: "name.ext" → "name (2).ext" …
        $dot = strrpos($name, '.');
        [$stem, $ext] = $dot > 0 ? [substr($name, 0, $dot), substr($name, $dot)] : [$name, ''];
        $target = $name;
        for ($i = 2; ; $i++) {
            $head = $this->nc_request('PROPFIND', $this->nc_dav_url($base, $user, $this->join_path($path, $target)), [
                'headers' => ['Depth: 0'],
            ]);
            if ($head['status'] === 404) {
                break;
            }
            if ($i > 50 || $head['status'] !== 207) {
                $this->api_failed($head, 'error_upload');
            }
            $target = $stem . ' (' . $i . ')' . $ext;
        }

        $res = $this->nc_request('PUT', $this->nc_dav_url($base, $user, $this->join_path($path, $target)), [
            'infile' => $tmp,
            'timeout' => max(60, (int) $this->rc->config->get('seafile_timeout', 30)) * 4,
        ]);

        if (!in_array($res['status'], [200, 201, 204], true)) {
            $this->api_failed($res, 'error_upload');
        }

        return $target;
    }

    // ---------------------------------------------------------------------
    // Seafile
    // ---------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private function sf_repos(): array
    {
        $res = $this->sf_api('GET', '/api2/repos/');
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

        return $repos;
    }

    /**
     * Account the stored token belongs to, cached in the session per token.
     * @return array{name:string, email:string, server:string}|null
     */
    private function sf_account(): ?array
    {
        $key = sha1((string) $this->get_token());
        $cached = $_SESSION['seafile_account'] ?? null;
        if (is_array($cached) && ($cached['key'] ?? '') === $key) {
            return $cached['data'];
        }

        $res = $this->sf_api('GET', '/api2/account/info/');
        $data = null;
        if ($res['status'] === 200 && is_array($res['data'])) {
            $email = (string) ($res['data']['contact_email'] ?? '') ?: (string) ($res['data']['email'] ?? '');
            $data = [
                'name' => (string) ($res['data']['name'] ?? ''),
                'email' => str_ends_with($email, '@auth.local') ? '' : $email,
                'server' => (string) parse_url((string) $this->get_url(), PHP_URL_HOST),
            ];
        }
        $_SESSION['seafile_account'] = ['key' => $key, 'data' => $data];

        return $data;
    }

    /** @return list<array{type:string, name:string, size:int, mtime:int}> */
    private function sf_list(string $repo_id, string $path): array
    {
        $res = $this->sf_api('GET', '/api2/repos/' . $repo_id . '/dir/', ['p' => $path]);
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

        return $this->sort_items($items);
    }

    /** @return array<string, mixed> */
    private function sf_share(string $repo_id, string $path, int $expire, string $password): array
    {
        $form = ['repo_id' => $repo_id, 'path' => $path];
        if ($expire > 0) {
            $form['expire_days'] = (string) $expire;
        }
        if ($password !== '') {
            $form['password'] = $password;
        }

        $res = $this->sf_api('POST', '/api/v2.1/share-links/', [], $form);
        $existing = false;

        if (in_array($res['status'], [400, 409], true)) {
            $detail = is_array($res['data']) ? (string) ($res['data']['error_msg'] ?? '') : '';
            $lookup = $this->sf_api('GET', '/api/v2.1/share-links/', ['repo_id' => $repo_id, 'path' => $path]);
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
        if (!in_array($res['status'], [200, 201], true) || !preg_match('#^https?://#i', $link)) {
            $this->api_failed($res, 'error_share');
        }

        return [
            'url' => $link,
            'name' => (string) ($res['data']['obj_name'] ?? $this->base_name($path)),
            'existing' => $existing,
            'password' => $existing ? !empty($res['data']['is_password_protected'] ?? $res['data']['password'] ?? false) : $password !== '',
            'expire_date' => $res['data']['expire_date'] ?? null,
        ];
    }

    private function sf_upload(string $repo_id, string $path, string $name, string $tmp): string
    {
        $res = $this->sf_api('GET', '/api2/repos/' . $repo_id . '/upload-link/', ['p' => $path]);
        $upload = is_string($res['data']) ? $res['data'] : '';
        if ($res['status'] !== 200 || !preg_match('#^https?://#i', $upload)) {
            $this->api_failed($res, 'error_upload');
        }

        $sep = str_contains($upload, '?') ? '&' : '?';
        $up = $this->request('POST', $upload . $sep . 'ret-json=1', [
            'multipart' => [
                'file' => new CURLFile($tmp, 'application/octet-stream', $name),
                'parent_dir' => $path,
                'replace' => '0',
            ],
            'timeout' => max(60, (int) $this->rc->config->get('seafile_timeout', 30)) * 4,
        ]);

        if ($up['status'] !== 200) {
            $this->api_failed($up, 'error_upload');
        }

        return is_array($up['data']) && isset($up['data'][0]['name']) ? (string) $up['data'][0]['name'] : $name;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string>|null $form
     * @return array{status:int, data:mixed, headers:array<string,string>, error:string, body:string}
     */
    private function sf_api(string $method, string $path, array $query = [], ?array $form = null): array
    {
        [$base, $token] = $this->sf_require();
        $url = $base . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');

        $res = $this->request($method, $url, ['form' => $form, 'token' => $token]);

        if ($res['status'] === 401 || $res['status'] === 403 && $path === '/api2/repos/') {
            // token revoked or invalid: forget it so the dialog offers to log in again
            $this->rc->user->save_prefs([self::PREF_TOKEN => '']);
            $this->json(['ok' => false, 'auth_required' => true, 'error' => $this->gettext('error_token')], 401);
        }

        return $res;
    }

    /** @return array{0:string, 1:string} */
    private function sf_require(): array
    {
        $url = $this->get_url();
        $token = $this->get_token();

        if ($url === null || $token === null) {
            $this->json(['ok' => false, 'auth_required' => true, 'need_url' => $url === null,
                'error' => $this->gettext('error_not_configured')], 401);
        }

        return [$url, $token];
    }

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
    // HTTP
    // ---------------------------------------------------------------------

    /**
     * @param array{form?:array<string,string>|null, multipart?:array<string,mixed>, body?:string, infile?:string,
     *              headers?:list<string>, token?:string|null, userpwd?:string, timeout?:int} $opts
     * @return array{status:int, data:mixed, headers:array<string,string>, error:string, body:string}
     */
    private function request(string $method, string $url, array $opts = []): array
    {
        $headers = array_merge(['Accept: application/json'], $opts['headers'] ?? []);
        if (!empty($opts['token'])) {
            $headers[] = 'Authorization: Token ' . $opts['token'];
        }

        $response_headers = [];
        $fp = null;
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

        if (!empty($opts['userpwd'])) {
            curl_setopt($ch, CURLOPT_USERPWD, $opts['userpwd']);
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        }

        if (isset($opts['infile'])) {
            $fp = fopen($opts['infile'], 'rb');
            curl_setopt_array($ch, [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $fp,
                CURLOPT_INFILESIZE => (int) filesize($opts['infile']),
            ]);
        } elseif (isset($opts['multipart'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['multipart']);
        } elseif (isset($opts['body'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
        } elseif (!empty($opts['form'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opts['form'], '', '&'));
        }

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $body === false ? curl_error($ch) : '';
        if ($fp) {
            fclose($fp);
        }

        if ($body === false) {
            rcube::raise_error(['code' => 600, 'file' => __FILE__, 'line' => __LINE__,
                'message' => 'seafile_links: cURL error: ' . $error . ' (' . $this->redact($url) . ')'], true, false);
            return ['status' => 0, 'data' => null, 'headers' => [], 'error' => $error, 'body' => ''];
        }

        $data = json_decode((string) $body, true);

        return [
            'status' => $status,
            'data' => json_last_error() === JSON_ERROR_NONE ? $data : null,
            'headers' => $response_headers,
            'error' => '',
            'body' => (string) $body,
        ];
    }

    /** Streams a file to disk. @return true|'size'|'auth'|'notfound'|'error' */
    private function download_to_file(string $url, string $target, int $limit, ?string $userpwd = null): bool|string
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
        if ($userpwd !== null) {
            curl_setopt($ch, CURLOPT_USERPWD, $userpwd);
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        }

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        fclose($fp);

        if ($too_big) {
            return 'size';
        }
        if ($status === 401) {
            return 'auth';
        }
        if ($status === 404) {
            return 'notfound';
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
            CURLOPT_USERAGENT => 'Roundcube-seafile_links/1.1',
        ];
    }

    // ---------------------------------------------------------------------
    // Validation helpers
    // ---------------------------------------------------------------------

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

    private function join_path(string $dir, string $name): string
    {
        return ($dir === '/' ? '' : $dir) . '/' . $name;
    }

    /** Unicode-safe basename() (the built-in one depends on the locale). */
    private function base_name(string $path): string
    {
        $pos = strrpos($path, '/');

        return $pos === false ? $path : substr($path, $pos + 1);
    }

    private function enc_path(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** @param list<array{type:string, name:string, size:int, mtime:int}> $items */
    private function sort_items(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => [$a['type'] !== 'dir', mb_strtolower($a['name'])]
            <=> [$b['type'] !== 'dir', mb_strtolower($b['name'])]);

        return $items;
    }

    private function clean_filename(string $name): string
    {
        $name = $this->base_name(str_replace('\\', '/', $name));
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

        if ($res['status'] === 404) {
            $this->json_error($this->gettext('error_notfound'), 404);
        }

        $detail = is_array($res['data']) ? (string) ($res['data']['error_msg'] ?? $res['data']['detail'] ?? '') : '';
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
