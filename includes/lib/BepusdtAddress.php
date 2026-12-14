<?php
namespace lib;

/** Wallet reservations are changed in the same transaction as their account or order. */
final class BepusdtAddress
{
    public static function claim($db,int $uid,string $type,string $address): void
    {
        if ($address==='') return;
        $key=[':family'=>BepusdtNetwork::family($type),':address'=>BepusdtNetwork::normalizeAddress($type,$address)];
        $db->exec('INSERT INTO pre_bepusdt_address (family,address,uid,created_at) VALUES (:family,:address,:uid,NOW()) ON DUPLICATE KEY UPDATE uid=uid',$key+[':uid'=>$uid]);
        $owner=$db->getColumn('SELECT uid FROM pre_bepusdt_address WHERE family=:family AND address=:address FOR UPDATE',$key);
        if ((int)$owner!==$uid) throw new \InvalidArgumentException('收款地址已绑定其他商户，请核对本人地址');
    }

    public static function releaseUnused($db,int $uid,string $type,string $address): void
    {
        if ($address==='') return;
        $family=BepusdtNetwork::family($type);
        $key=[':family'=>$family,':address'=>BepusdtNetwork::normalizeAddress($type,$address),':uid'=>$uid];
        if (!$db->getColumn('SELECT uid FROM pre_bepusdt_address WHERE family=:family AND address=:address AND uid=:uid FOR UPDATE',$key)) return;
        $types=array_keys(array_filter(BepusdtNetwork::TYPES,static fn($n)=>$n['family']===$family));
        // Values come only from the fixed catalog. The default DB collation folds Base58 case.
        $in="('".implode("','",$types)."')";
        $params=[':uid'=>$uid,':address'=>$key[':address']];
        if ($db->getColumn("SELECT 1 FROM pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid
            JOIN pre_channel C ON C.id=S.channel JOIN pre_type T ON T.id=C.type WHERE A.uid=:uid AND A.deleted_at IS NULL
            AND T.name IN $in AND BINARY A.address=:address LIMIT 1",$params)) return;
        if ($db->getColumn("SELECT 1 FROM pre_bepusdt_order WHERE uid=:uid AND account_id>0 AND network IN $in
            AND state IN ('creating','waiting','unknown') AND BINARY ".($family==='evm'?'LOWER(address)':'address')."=:address LIMIT 1",$params)) return;
        $db->exec('DELETE FROM pre_bepusdt_address WHERE family=:family AND address=:address AND uid=:uid',$key);
    }
}
