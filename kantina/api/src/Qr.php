<?php
/**
 * QR codes for pickup, check-in and the student ID card (external API: goQR.me, api.qrserver.com).
 *
 *   GET /qr?data=KTN-90214   → { data, image: "data:image/svg+xml;base64,…", cached }
 *
 * Kantina asks the QR API to draw the code once, then keeps the picture in kv_store,
 * so the same order/reservation/ID never calls the API twice (faster, and it still
 * works if the API is down later). The page shows `image` in an <img>.
 *
 * Only short reference-like text is allowed (order refs, reservation refs, student IDs),
 * so our server can't be used as a free QR service for anything else.
 */
final class Qr
{
    private const DEFAULT_API = 'https://api.qrserver.com/v1/create-qr-code/';

    public static function routes(Router $r): void
    {
        $r->get('/qr', [self::class, 'show'], [Auth::any()]);
    }

    public static function show(Request $req): array
    {
        $d = Validator::check($req->query, [
            'data' => 'required|string|max:40|regex:/^[A-Za-z0-9-]+$/',
        ]);
        $data = $d['data'];
        $key = 'qr:' . sha1($data);

        $cached = Support::kvGet($key);
        if (is_string($cached) && $cached !== '') {
            return ['data' => $data, 'image' => $cached, 'cached' => true];
        }

        $url = Config::get('qr.api_url', self::DEFAULT_API) . '?' . http_build_query([
            'data' => $data,
            'size' => '240x240',
            'format' => 'svg',   // sharp at any size, and small
            'ecc' => 'M',        // error correction: still scans if ~15% is smudged
            'qzone' => 1,        // a thin white border so phones find the edges
        ]);
        $res = HttpClient::request('GET', $url, null, ['Accept: image/svg+xml'], 6);
        if (!$res['ok'] || stripos($res['raw'], '<svg') === false) {
            throw new HttpError(502, 'qr_unavailable', "Couldn't make the QR code right now. Use the reference number instead.");
        }

        // A data: URL inside <img> can't run scripts, so the SVG from outside is safe to show.
        $image = 'data:image/svg+xml;base64,' . base64_encode($res['raw']);
        Support::kvSet($key, $image);
        return ['data' => $data, 'image' => $image, 'cached' => false];
    }
}
