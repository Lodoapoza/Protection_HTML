<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/** Cas d'usage : génération d'un fichier protégé, renouvellement. */
final class Service
{
    public const DEFAULT_BLOCK = "Votre licence a expiré.\nVeuillez contacter l'éditeur pour obtenir une clé de renouvellement.";

    /**
     * @param array<string,mixed> $in author, company, contact, product, client, lic_id, expiry(ts), block_msg, telemetry(bool), prefix, tel_url
     * @return array{html:string,lic:string,filename:string,warnings:list<string>,exp:int,bytes:int,files:int}
     */
    public static function generate(array $in, string $srcPath, string $srcName): array
    {
        $author = self::txt($in['author'] ?? '', 120);
        $company = self::txt($in['company'] ?? '', 120);
        $contact = self::txt($in['contact'] ?? '', 160);
        $product = self::txt($in['product'] ?? '', 120);
        $client = self::txt($in['client'] ?? '', 160);
        if ($author === '' && $company === '') {
            throw new \InvalidArgumentException('Renseignez au moins le nom de l’auteur ou de l’entreprise.');
        }
        if ($product === '' || $client === '') {
            throw new \InvalidArgumentException('Le nom du produit et le nom du client sont obligatoires.');
        }
        $lic = Lic::normalizeId((string) ($in['lic_id'] ?? ''));
        if ($lic === '') {
            $lic = Lic::newId();
        }
        if (!Lic::validId($lic)) {
            throw new \InvalidArgumentException('Identifiant de licence invalide (A-Z, 0-9 et tirets, 4 à 40 caractères).');
        }
        if (Db::one('SELECT 1 FROM licenses WHERE lic_id = ?', [$lic]) !== null) {
            throw new \InvalidArgumentException("L’identifiant {$lic} existe déjà dans le registre.");
        }
        $exp = (int) ($in['expiry'] ?? 0);
        if ($exp <= time()) {
            throw new \InvalidArgumentException('La date d’expiration doit être dans le futur.');
        }
        $block = trim(str_replace("\r", '', (string) ($in['block_msg'] ?? '')));
        $block = $block !== '' ? mb_substr($block, 0, 1000) : self::DEFAULT_BLOCK;

        $head = (string) @file_get_contents($srcPath, false, null, 0, 4);
        $isZip = str_ends_with(strtolower($srcName), '.zip') || $head === "PK\x03\x04";
        $bundle = $isZip
            ? Bundler::fromZipFile($srcPath)
            : Bundler::fromHtmlString((string) file_get_contents($srcPath));

        $keys = Keys::load();
        $plain = Watermark::injectPlain($bundle['html'], $lic, $keys['secret']);

        $telemetry = !empty($in['telemetry']);
        $telUrl = $telemetry ? (string) ($in['tel_url'] ?? '') : '';
        $titulaire = trim($author . ($author !== '' && $company !== '' ? ' - ' : '') . $company);
        $prefix = Lic::prefix($product, (string) ($in['prefix'] ?? ''));
        $tt = Lic::telToken($lic, $keys['secret']);

        $html = Builder::build([
            'lic' => $lic, 'client' => $client, 'product' => $product, 'exp' => $exp, 'blk' => $block,
            'contact' => $contact, 'tm' => $telUrl, 'tt' => $telemetry ? $tt : '', 'titulaire' => $titulaire,
        ], $plain, $keys);

        Db::run(
            'INSERT INTO licenses(lic_id, client, product, created_at, exp_initial, exp_current, variant, author, company, contact, telemetry, block_msg, prefix, tel_token, source_name, out_bytes, warnings)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$lic, $client, $product, time(), $exp, $exp, Builder::VARIANT, $author, $company, $contact, $telemetry ? 1 : 0,
                $block, $prefix, $tt, mb_substr($srcName, 0, 200), strlen($html), implode("\n", $bundle['warnings'])]
        );

        return [
            'html' => $html,
            'lic' => $lic,
            'filename' => slug($product) . '_' . slug($client) . '_' . $lic . '.html',
            'warnings' => $bundle['warnings'],
            'exp' => $exp,
            'bytes' => strlen($html),
            'files' => $bundle['files'],
        ];
    }

    /** @return array{key:string,exp:int,lic:string,client:string} */
    public static function renew(string $licId, int $newExp): array
    {
        $licId = Lic::normalizeId($licId);
        $row = Db::one('SELECT * FROM licenses WHERE lic_id = ?', [$licId]);
        if ($row === null) {
            throw new \InvalidArgumentException('Licence inconnue : ' . $licId);
        }
        if ($newExp <= time()) {
            throw new \InvalidArgumentException('La nouvelle date d’expiration doit être dans le futur.');
        }
        $key = Lic::renewalKey($licId, $newExp, (string) $row['prefix'], Keys::load()['sk']);
        Db::run('INSERT INTO renewals(lic_id, new_exp, created_at, key_text) VALUES(?,?,?,?)', [$licId, $newExp, time(), $key]);
        if ($newExp > (int) $row['exp_current']) {
            Db::run('UPDATE licenses SET exp_current = ? WHERE lic_id = ?', [$newExp, $licId]);
        }
        return ['key' => $key, 'exp' => $newExp, 'lic' => $licId, 'client' => (string) $row['client']];
    }

    private static function txt(mixed $v, int $max): string
    {
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $v));
        return mb_substr($s, 0, $max);
    }
}
