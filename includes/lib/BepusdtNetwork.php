<?php
namespace lib;

final class BepusdtNetwork
{
    // Reviewed against BEpusdt v1.24.2; never form arbitrary coin/network pairs.
    public const TYPES = [
        'usdt.trc20'=>['coin'=>'USDT','network'=>'TRON (TRC20)','family'=>'tron'],
        'usdt.erc20'=>['coin'=>'USDT','network'=>'Ethereum (ERC20)','family'=>'evm'],
        'usdt.bep20'=>['coin'=>'USDT','network'=>'BSC (BEP20)','family'=>'evm'],
        'usdt.polygon'=>['coin'=>'USDT','network'=>'Polygon','family'=>'evm'],
        'usdt.arbitrum'=>['coin'=>'USDT','network'=>'Arbitrum One','family'=>'evm'],
        'usdt.solana'=>['coin'=>'USDT','network'=>'Solana','family'=>'solana'],
        'usdc.erc20'=>['coin'=>'USDC','network'=>'Ethereum (ERC20)','family'=>'evm'],
        'usdc.bep20'=>['coin'=>'USDC','network'=>'BSC (BEP20)','family'=>'evm'],
        'usdc.polygon'=>['coin'=>'USDC','network'=>'Polygon','family'=>'evm'],
        'usdc.arbitrum'=>['coin'=>'USDC','network'=>'Arbitrum One','family'=>'evm'],
        'usdc.base'=>['coin'=>'USDC','network'=>'Base','family'=>'evm'],
        'usdc.solana'=>['coin'=>'USDC','network'=>'Solana','family'=>'solana'],
    ];

    public static function label($type)
    {
        if (!isset(self::TYPES[$type])) throw new \InvalidArgumentException('不支持的币种与网络');
        return self::TYPES[$type]['coin'].' / '.self::TYPES[$type]['network'];
    }

    public static function family($type)
    {
        self::label($type);
        return self::TYPES[$type]['family'];
    }

    public static function address($type,$address)
    {
        self::label($type);
        if ($address==='') return;
        $patterns=['tron'=>'/\AT[1-9A-HJ-NP-Za-km-z]{33}\z/D','evm'=>'/\A0x[0-9a-fA-F]{40}\z/D','solana'=>'/\A[1-9A-HJ-NP-Za-km-z]{32,44}\z/D'];
        $family=self::TYPES[$type]['family'];
        if (!preg_match($patterns[$family],$address) || ($family==='solana' && self::base58Length($address)!==32) || ($family==='tron' && self::base58Length($address)!==25)) throw new \InvalidArgumentException('收款地址与所选网络不符');
    }

    public static function normalizeAddress(string $type,string $address): string
    {
        self::address($type,$address);
        return self::receiptAddress($type,$address);
    }

    public static function sameAddress(string $type,string $a,string $b): bool
    {
        return self::receiptAddress($type,$a)===self::receiptAddress($type,$b);
    }

    // Administrator plugins also support older types outside the merchant catalog.
    public static function receiptAddress(string $type,string $address): string
    {
        $evm=(self::TYPES[$type]['family']??null)==='evm' || in_array($type,['usdt.xlayer','usdc.xlayer'],true);
        return $evm?strtolower($address):$address;
    }

    private static function base58Length($value)
    {
        $alphabet='123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';$bytes=[];
        foreach (str_split($value) as $char) {
            $carry=strpos($alphabet,$char);
            foreach ($bytes as $i=>$byte) { $carry+=$byte*58;$bytes[$i]=$carry&255;$carry>>=8; }
            while ($carry>0) { $bytes[]=$carry&255;$carry>>=8; }
        }
        return count($bytes)+strspn($value,'1');
    }

    public static function parents(array $conf)
    {
        $parents=json_decode($conf['bepusdt_parents']??'{}',true);
        if (!is_array($parents)) $parents=[];
        $parents=array_intersect_key($parents,self::TYPES);
        if (!empty($conf['bepusdt_parent'])) $parents['usdt.trc20']=(int)$conf['bepusdt_parent'];
        return $parents;
    }

    private static function templates($db,array $parents,?array $groupChannels,bool $lock=false): array
    {
        if (!$parents) return [];
        $ids=implode(',',array_map('intval',array_values($parents)));
        $rows=$db->getAll("SELECT C.id,C.type,C.config,C.apptype,C.paymin,C.paymax,C.timestart,C.timestop,T.name FROM pre_channel C JOIN pre_type T ON T.id=C.type
            WHERE C.id IN ($ids) AND C.plugin='bepusdt' AND C.mode=1 AND C.status=0 AND C.daystatus=0 AND T.status=1".($lock?' FOR SHARE':''));
        $templates=array_column($rows?:[],null,'id');
        $result=[];
        foreach ($parents as $type=>$id) {
            $p=$templates[(int)$id]??null;
            if (!$p || $p['name']!==$type || (json_decode($p['config'],true)['bepusdt_managed']??null)!==1) continue;
            if (isset($groupChannels[$p['type']]['channel']) && (int)$groupChannels[$p['type']]['channel']===0) continue;
            $result[$type]=$p;
        }
        return $result;
    }

    public static function available($db,array $conf,?array $groupChannels=null): array
    {
        $result=[];
        foreach (self::templates($db,self::parents($conf),$groupChannels) as $type=>$template) {
            $result[]=['type'=>$type,'name'=>self::label($type),'family'=>self::family($type)];
        }
        return $result;
    }

    public static function requireTemplate($db,array $conf,string $type,int $channel,array $groupChannels,bool $lock=false): array
    {
        $parents=array_intersect_key(self::parents($conf),[$type=>true]);
        $template=self::templates($db,$parents,$groupChannels,$lock)[$type]??null;
        if (!$template || (int)$template['id']!==$channel) throw new \InvalidArgumentException('该币种网络的支付方式或商户直收模板已关闭，请联系管理员');
        return $template;
    }
}
