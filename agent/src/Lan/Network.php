<?php

namespace PiliAgent\Lan;

/** Which addresses may use the venue network service. CIDR ranges, IPv4 and IPv6. */
final class Network
{
    /** This PC and the private ranges used by venue Wi-Fi and LAN. */
    public const DEFAULT_ALLOWED = ['127.0.0.0/8', '::1/128', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7', 'fe80::/10'];

    /** @param list<string> $ranges */
    public static function allowed(string $ip, array $ranges): bool
    {
        // An IPv4 client seen through an IPv6 socket (::ffff:192.168.1.20).
        if (str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        foreach ($ranges as $range) {
            [$subnet, $bits] = array_pad(explode('/', $range, 2), 2, null);
            $net = @inet_pton((string) $subnet);
            if ($net === false || strlen($net) !== strlen($address)) {
                continue;
            }
            $bits = $bits === null ? strlen($net) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;
            if (substr($address, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            if ($rest === 0 || ((ord($address[$bytes]) ^ ord($net[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }
}
