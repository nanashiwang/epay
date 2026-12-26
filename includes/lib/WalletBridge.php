<?php
namespace lib;

// Authenticates the MetaAPI server, independently of payment and gateway keys.
final class WalletBridge
{
    public static function config(): array
    {
        $path=getenv('EPAY_WALLET_BRIDGE_FILE')?:'';
        if (!str_starts_with($path,'/') || !($path=realpath($path)) || str_starts_with($path,ROOT)
            || !is_file($path) || (fileperms($path)&0037) || filesize($path)>4096) {
            throw new \RuntimeException('bridge_disabled');
        }
        $c=json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
        if (!is_array($c) || !is_string($c['pid']??null) || !preg_match('/^[1-9][0-9]{0,9}$/D',$c['pid'])
            || !is_string($c['secret']??null) || !preg_match('/^[0-9a-f]{64}$/D',$c['secret'])
            || !is_string($c['origin']??null) || !preg_match('~^https://[a-z0-9.-]+\.[a-z0-9-]+$~D',$c['origin'])) {
            throw new \RuntimeException('bridge_disabled');
        }
        return ['pid'=>$c['pid'],'origin'=>$c['origin'],'secret'=>hex2bin($c['secret']),'ledger'=>$path.'.nonces'];
    }

    public static function authenticate(array $c,string $body,string $sig,string $origin): array
    {
        if ($origin!==$c['origin'] || strlen($body)>4096 ||
            !hash_equals(hash_hmac('sha256',"epay-wallet-v1\n".$body,$c['secret']),$sig)) {
            throw new \RuntimeException('denied');
        }
        $r=json_decode($body,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($r) || ($r['pid']??null)!==$c['pid'] || ($r['origin']??null)!==$origin
            || !is_int($r['actor']??null) || $r['actor']<1 || !is_int($r['issued']??null) || abs(time()-$r['issued'])>60
            || !is_string($r['nonce']??null) || !preg_match('/^[a-f0-9]{32}$/D',$r['nonce'])) {
            throw new \RuntimeException('denied');
        }
        self::consume($c['ledger'],$r['nonce'],$r['issued']);
        return $r;
    }

    // A pre-created private file shared by PHP workers. Never truncate before locking.
    private static function consume(string $path,string $nonce,int $issued): void
    {
        if (is_link($path) || !is_file($path) || (fileperms($path)&0077) || !($f=fopen($path,'r+b'))) {
            throw new \RuntimeException('ledger');
        }
        try {
            if (!flock($f,LOCK_EX)) throw new \RuntimeException('ledger');
            $now=time();
            $text=stream_get_contents($f,262145);
            if ($text===false || strlen($text)>262144 || abs($now-$issued)>60) throw new \RuntimeException('ledger');
            $entries=$text===''?[]:json_decode($text,true,4,JSON_THROW_ON_ERROR);
            $entries=array_filter($entries,static fn($expiry)=>$expiry>=$now);
            if (isset($entries[$nonce]) || count($entries)>=4096) throw new \RuntimeException('denied');
            $entries[$nonce]=$issued+60;
            $next=json_encode($entries,JSON_THROW_ON_ERROR);
            if (!rewind($f) || fwrite($f,$next)!==strlen($next) || !ftruncate($f,strlen($next)) || !fflush($f)) {
                throw new \RuntimeException('ledger');
            }
        } finally { fclose($f); }
    }

    public static function responseSignature(array $c,string $nonce,string $body): string
    {
        return hash_hmac('sha256',"epay-wallet-result-v1\n".$nonce."\n".$body,$c['secret']);
    }
}
