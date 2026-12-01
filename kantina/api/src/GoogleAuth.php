<?php
/**
 * "Sign in with Google" for students (external API: Google Identity Services).
 *
 *   GET  /auth/google   is the Google button turned on? (and the public Client ID the page needs)
 *   POST /auth/google   { credential }                → signed in (the Google email matches a student)
 *                                                      or { needs_student_id: true } (new to Kantina)
 *                       { credential, student_id, … } → creates the account, then signed in
 *
 * How it works:
 *   1. Google's button (in the browser) gives the page an ID token, a JWT signed by Google.
 *   2. The page sends it here. We never trust it as is: we ask Google's tokeninfo
 *      endpoint whether it's real, then check it was made for OUR Client ID.
 *   3. The verified email is matched to a student account, and we answer with a normal
 *      Kantina token, exactly like POST /auth/login.
 */
final class GoogleAuth
{
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    public static function routes(Router $r): void
    {
        $r->get('/auth/google', [self::class, 'config']);
        $r->post('/auth/google', [self::class, 'signIn']);
    }

    private static function clientId(): string
    {
        return trim((string) Config::get('google.client_id', ''));
    }

    private static function allowedDomain(): string
    {
        return strtolower(trim((string) Config::get('google.allowed_domain', '')));
    }

    /** GET /auth/google: the sign-in page asks this before showing the Google button. */
    public static function config(Request $req): array
    {
        $clientId = self::clientId();
        return [
            'enabled' => $clientId !== '',
            'client_id' => $clientId !== '' ? $clientId : null,   // public by design: it's in Google's button too
            'allowed_domain' => self::allowedDomain() ?: null,
        ];
    }

    /** POST /auth/google */
    public static function signIn(Request $req): array
    {
        if (self::clientId() === '') {
            throw new HttpError(503, 'google_not_configured', 'Sign in with Google is not set up on this server.');
        }
        $body = $req->body();
        $credential = trim((string) ($body['credential'] ?? ''));
        if ($credential === '') {
            throw new HttpError(422, 'validation_error', 'Missing the Google credential.', ['credential' => 'Required.']);
        }
        $google = self::verify($credential);
        $email = strtolower($google['email']);

        // 1. Already a student with this email → sign in.
        $user = Db::one("SELECT * FROM users WHERE role = 'student' AND email = ?", [$email]);
        if ($user) {
            return ['token' => Auth::token($user), 'user' => Auth::format($user), 'created' => false];
        }
        if (Db::value('SELECT 1 FROM users WHERE email = ?', [$email])) {
            // A staff account uses this email: staff sign in on the store console instead.
            throw new HttpError(409, 'account_exists', 'This Google account belongs to a store account. Use the store login.');
        }

        // 2. New to Kantina: we need a student ID first (Google doesn't know it).
        if (empty($body['student_id'])) {
            return [
                'needs_student_id' => true,
                'profile' => ['name' => $google['name'] ?? '', 'email' => $email],
            ];
        }

        // 3. Second step: create the student account, then sign in.
        $d = Validator::check($body, [
            'student_id' => 'required|string|regex:/^\d{2}-\d{4,5}$/',
            'program' => 'string|max:60',
        ]);
        if (Db::value('SELECT 1 FROM users WHERE student_id = ?', [$d['student_id']])) {
            throw new HttpError(409, 'account_exists', 'This student ID already has an account.', [
                'student_id' => 'This student ID already has an account. Sign in with your password, or use the Google account you signed up with.',
            ]);
        }
        $name = trim((string) ($google['name'] ?? ''));
        try {
            $id = Db::insert('users', [
                'role' => 'student',
                'student_id' => $d['student_id'],
                'email' => $email,
                'name' => $name !== '' ? mb_substr($name, 0, 120) : strstr($email, '@', true),
                'program' => $d['program'] ?? null,
                // No password: this student signs in with Google. A random hash that nobody knows
                // keeps the column filled and makes password sign-in impossible for this account.
                'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {   // the same ID or email was saved a moment ago
                throw new HttpError(409, 'account_exists', 'An account with this student ID or email already exists.');
            }
            throw $e;
        }
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$id]);
        return [['token' => Auth::token($user), 'user' => Auth::format($user), 'created' => true], 201];
    }

    /**
     * Ask Google whether the ID token is real, then check it is for us.
     * Returns Google's answer (email, name, hd, …) or throws 401/403/502.
     */
    private static function verify(string $credential): array
    {
        $url = Config::get('google.tokeninfo_url', 'https://oauth2.googleapis.com/tokeninfo')
            . '?id_token=' . rawurlencode($credential);
        $res = HttpClient::request('GET', $url, null, [], 6);

        if ($res['status'] === 0 || $res['status'] >= 500) {
            throw new HttpError(502, 'google_unavailable', "Couldn't reach Google. Please try again in a moment.");
        }
        $t = is_array($res['body']) ? $res['body'] : [];
        // Google says 400 for a fake, changed or expired token.
        if (!$res['ok'] || empty($t['email'])) {
            throw new HttpError(401, 'invalid_google_token', 'Google sign-in failed. Please try again.');
        }
        // Real token, but is it for OUR app? A token made for another website must not work here.
        if (($t['aud'] ?? '') !== self::clientId() || !in_array($t['iss'] ?? '', self::ISSUERS, true)) {
            throw new HttpError(401, 'invalid_google_token', 'This Google sign-in was not made for Kantina.');
        }
        if ((int) ($t['exp'] ?? 0) < time()) {
            throw new HttpError(401, 'invalid_google_token', 'The Google sign-in expired. Please try again.');
        }
        if (($t['email_verified'] ?? '') !== 'true' && ($t['email_verified'] ?? null) !== true) {
            throw new HttpError(403, 'email_not_verified', 'Verify your email with Google first.');
        }
        $domain = self::allowedDomain();
        if ($domain !== '' && strtolower((string) ($t['hd'] ?? '')) !== $domain) {
            throw new HttpError(403, 'wrong_domain', "Use your @$domain Google account.");
        }
        return $t;
    }
}
