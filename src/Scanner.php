<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/**
 * Investigation de fuite : analyse un fichier suspect (protégé OU déjà déchiffré) et
 * rapproche chaque indice des licences émises. Aucun contenu du fichier n'est exécuté
 * ni restitué tel quel : seuls des indices normalisés sont affichés.
 */
final class Scanner
{
    private const WEIGHT = ['zw' => 5, 'honeypot' => 5, 'css' => 4, 'token' => 4, 'plain' => 3];

    /**
     * @return array{
     *   matches: list<array{lic:array<string,mixed>,score:int,confidence:string,evidence:list<string>}>,
     *   unknown_ids: list<string>, bytes:int, zw_runs:int
     * }
     */
    public static function scan(string $content): array
    {
        $keys = Keys::load();
        $zwIds = array_values(array_unique(Watermark::decodeAll($content)));
        $tokenLic = self::tokenLic($content, $keys['pk']);

        $matches = [];
        $known = [];
        foreach (Db::all('SELECT * FROM licenses ORDER BY created_at DESC') as $lic) {
            $id = (string) $lic['lic_id'];
            $known[$id] = true;
            $ev = [];
            $score = 0;
            if (in_array($id, $zwIds, true)) {
                $ev[] = 'Filigrane invisible (caractères Unicode U+200B/U+200C) décodé : ' . $id;
                $score += self::WEIGHT['zw'];
            }
            foreach (Watermark::honeypots($id, $keys['secret']) as $kind => $val) {
                if (str_contains($content, $val)) {
                    $ev[] = 'Piège à miel « ' . $kind . ' » retrouvé (fausse clé propre à cette licence)';
                    $score += self::WEIGHT['honeypot'];
                }
            }
            $css = Watermark::cssMark($id, $keys['secret']);
            if (str_contains($content, '--wm-id:"' . $css['id'] . '"') || str_contains($content, '--wm-tint:' . $css['tint'])) {
                $ev[] = 'Variable CSS fantôme --wm-* correspondante';
                $score += self::WEIGHT['css'];
            }
            if ($tokenLic === $id) {
                $ev[] = 'Jeton de licence signé présent et authentique (signature Ed25519 valide)';
                $score += self::WEIGHT['token'];
            }
            if (str_contains($content, $id)) {
                $ev[] = 'ID de licence en clair dans le fichier (avertissement juridique ou code)';
                $score += self::WEIGHT['plain'];
            }
            if ($score > 0) {
                $matches[] = [
                    'lic' => $lic,
                    'score' => $score,
                    'confidence' => $score >= 8 ? 'Certaine' : ($score >= 5 ? 'Forte' : 'Faible'),
                    'evidence' => $ev,
                ];
            }
        }
        usort($matches, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        $unknown = array_values(array_filter($zwIds, static fn(string $i): bool => !isset($known[$i])));
        return ['matches' => $matches, 'unknown_ids' => $unknown, 'bytes' => strlen($content), 'zw_runs' => count($zwIds)];
    }

    /** Retourne l'ID du jeton embarqué si sa signature est valide, sinon null. */
    private static function tokenLic(string $content, string $pk): ?string
    {
        if (!preg_match('~<script[^>]+id="pw-tok"[^>]*>(.*?)</script>~s', $content, $m)) {
            return null;
        }
        $t = json_decode(trim($m[1]), true);
        if (!is_array($t) || !isset($t['p'], $t['s'])) {
            return null;
        }
        $p = base64_decode((string) $t['p'], true);
        $s = base64_decode((string) $t['s'], true);
        if ($p === false || $s === false || strlen($s) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        if (!sodium_crypto_sign_verify_detached($s, $p, $pk)) {
            return null;
        }
        $c = json_decode($p, true);
        return is_array($c) && isset($c['lic']) ? (string) $c['lic'] : null;
    }
}
