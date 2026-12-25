<?php

namespace App\Services\EdutrustPay;

use EdutrustPay\Contract\Signer;
use Illuminate\Support\Facades\Http;

/**
 * Asks the console whether the key works, and whose key it is.
 *
 * A check-in rather than a report: it carries no figures, is signed exactly as a
 * report is, and tells the body this institution is alive. It catches the most
 * likely real failure, a key replaced on the console and never here, which
 * nothing else notices until the reports start bouncing at month end.
 *
 * It names the institution reference of the settings. A good key beside another
 * school's reference used to pass, and every report after it was refused. A
 * console that looks at the reference answers with the school's name, or
 * refuses; an older one takes it as before, and then this says so.
 */
final class ConnectionCheck
{
    /** The console knows these notes and puts them in its own words. */
    public const FROM_THE_PAGE = 'Connection test from the institution settings screen.';

    public const FROM_THE_DOCTOR = 'Credential check from edutrustpay:doctor.';

    private const COPY_BOTH = ' Reports would be refused. Copy the reference and the key again, both from the page of the same school on the console.';

    /**
     * @param  array{endpoint: string, institution_ref: string, key_id: string, secret: string}  $settings
     * @return array{ok: bool, reached: bool, message: string}  not reached: nothing was learned about the key
     */
    public static function run(array $settings, string $note): array
    {
        $endpoint = rtrim($settings['endpoint'], '/');
        $body = (string) json_encode(['note' => $note, 'institution_ref' => $settings['institution_ref']]);
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');

        try {
            $response = Http::withHeaders([
                'X-Edutrust-Key-Id' => $settings['key_id'],
                'X-Edutrust-Timestamp' => $timestamp,
                'X-Edutrust-Signature' => Signer::signRaw($body, $timestamp, $settings['secret']),
                'Accept' => 'application/json',
            ])->withBody($body, 'application/json')
                ->timeout(15)
                ->post($endpoint.'/api/v1/heartbeat');
        } catch (\Throwable) {
            return self::answer(false, 'Could not reach '.$endpoint.'. Reports queue locally and retry, so this is not necessarily a problem with the credentials.', false);
        }

        $school = self::text($response->json('institution.name'));
        $ref = self::text($response->json('institution.ref'));
        $error = $response->json('error');
        $sentence = self::text($response->json('message'));

        // Before 401: an older console says it with that code.
        if ($error === 'institution_inactive') {
            return self::answer(false, ($sentence ?? 'This school is switched off on the console.').' '.OutboxService::WAITS_FOR_THAT);
        }

        if ($response->status() === 401) {
            /*
             * The console answers an unknown key and a bad signature
             * identically, on purpose, so live key ids cannot be enumerated.
             * Say what to check rather than guessing which it was.
             */
            return self::answer(false, 'Rejected. The key id or secret is wrong, or the key has been rotated or revoked on the platform. Ask the operator to reissue it, and put the new values under Settings, EdutrustPay Reporting.');
        }

        $received = OutboxService::received($response, 'heartbeat');

        // The console refuses another school's reference; or it only says whose
        // key it is, and the two are compared here.
        if ($error === 'institution_mismatch' || ($received && $ref !== null && strcasecmp($ref, trim($settings['institution_ref'])) !== 0)) {
            return self::answer(false, ($school !== null
                ? 'The key works, but it belongs to '.$school.', and the institution reference given here is not the one of that school.'
                : 'The key works, but the institution reference given here is not the one it was issued for.').self::COPY_BOTH);
        }

        if ($received) {
            return self::answer(true, $school !== null
                ? 'Connected as '.$school.'. The key and the reference are those of this school on the console, and a check-in was recorded for it.'
                : 'Accepted by '.$endpoint.'. A check-in was recorded for the school this key belongs to. This console does not say which school that is, so compare the institution reference with the one you were given.');
        }

        if (! is_array($response->json()) && $response->status() < 500) {
            return self::answer(false, $endpoint.' answered with a web page instead of the EdutrustPay console (HTTP '.$response->status().'). If this internet connection asks to sign in first, as a hotspot does, sign in. If not, check the console address.');
        }

        // An error over there passes, like a missing network.
        return self::answer(false, 'Unexpected response (HTTP '.$response->status().') from '.$endpoint.'.'.($sentence !== null ? ' It says: '.$sentence : ''), $response->status() < 500);
    }

    /** @return array{ok: bool, reached: bool, message: string} */
    private static function answer(bool $ok, string $message, bool $reached = true): array
    {
        return ['ok' => $ok, 'reached' => $reached, 'message' => $message];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 200) : null;
    }
}
