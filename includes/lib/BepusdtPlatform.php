<?php
namespace lib;

/** The platform operates the gateway. Each merchant still owns the destination wallet. */
final class BepusdtPlatform
{
    private const PURPOSE = 'bepusdt-platform';
    private const COLUMNS = [
        'gateway_mode'=>"varchar(16) NOT NULL DEFAULT 'self'",
        'revision'=>'int unsigned NOT NULL DEFAULT 1',
        'active_address_key'=>'varchar(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL',
    ];

    public static function ensureSchema($db): void
    {
        foreach (explode(';', file_get_contents(ROOT.'install/bepusdt.sql')) as $sql) {
            if (trim($sql)!=='') $db->exec($sql);
        }
        if (!$db->getColumn("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='pre_bepusdt_platform' AND column_name='free_accounts'")) {
            $db->exec('ALTER TABLE pre_bepusdt_platform ADD free_accounts tinyint unsigned NOT NULL DEFAULT 0');
        }
        foreach (self::COLUMNS as $column=>$definition) {
            if (!$db->getColumn("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='pre_bepusdt_account' AND column_name=:col", [':col'=>$column])) {
                $db->exec("ALTER TABLE pre_bepusdt_account ADD `$column` $definition");
            }
        }
        if (!self::hasWalletIndex($db)) {
            $db->exec('ALTER TABLE pre_bepusdt_account ADD UNIQUE KEY uniq_bepusdt_active_addr (active_address_key)');
        }
        DbTransaction::run($db,static function() use ($db) {
            // Presence of this singleton marks completion of the ownership backfill. DDL alone is insufficient.
            $db->exec("INSERT INTO pre_bepusdt_platform (id,secret,networks,updated_at) VALUES (1,'','[]',NOW()) ON DUPLICATE KEY UPDATE id=id");
            $rows=$db->getAll("SELECT A.id,A.uid,A.address,A.deleted_at,A.gateway_mode,A.active_address_key,T.name trade_type FROM pre_bepusdt_account A
                LEFT JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid LEFT JOIN pre_channel C ON C.id=S.channel LEFT JOIN pre_type T ON T.id=C.type
                WHERE A.address<>'' ORDER BY A.id FOR UPDATE");
            foreach ($rows as $row) {
                if (!isset(BepusdtNetwork::TYPES[$row['trade_type']])) {
                    if ($row['deleted_at']) continue;
                    throw new \RuntimeException('请核对旧账号 #'.$row['id'].' 的商户、子通道和币种网络后重新执行迁移');
                }
                $address=BepusdtNetwork::normalizeAddress($row['trade_type'],$row['address']);
                if (!$row['deleted_at']) BepusdtAddress::claim($db,$row['uid'],$row['trade_type'],$address);
                $active=(!$row['deleted_at'] && $row['gateway_mode']==='platform')?$row['trade_type'].':'.$address:null;
                if ($row['address']!==$address || $active!==$row['active_address_key']) {
                    $db->update('bepusdt_account',['address'=>$address,'active_address_key'=>$active],['id'=>$row['id']]);
                }
            }
            // A merchant can have edited/archived an account with a receipt still outstanding before this migration.
            $orders=$db->getAll("SELECT trade_no,uid,network,address,config_snapshot FROM pre_bepusdt_order WHERE account_id>0 AND state IN ('creating','waiting','unknown') FOR UPDATE");
            foreach ($orders as $order) {
                $address=$order['address'];
                if (!$address) $address=GatewaySecrets::decrypt($order['config_snapshot'],$order['uid'])['address']??'';
                if ($address==='') continue;
                $address=BepusdtNetwork::normalizeAddress($order['network'],$address);
                BepusdtAddress::claim($db,$order['uid'],$order['network'],$address);
                if ($order['address']!==$address) $db->update('bepusdt_order',['address'=>$address],['trade_no'=>$order['trade_no']]);
            }
            // Keep original signed evidence and ciphertext. Re-key only previously mixed-case EVM receipts.
            $evm=array_keys(array_filter(BepusdtNetwork::TYPES,static fn($n)=>$n['family']==='evm'));
            $types="('".implode("','",array_merge($evm,['usdt.xlayer','usdc.xlayer']))."')";
            $db->exec("UPDATE pre_bepusdt_order SET receipt_key=SHA2(CONCAT(network,'|',LOWER(address),'|',txid),256)
                WHERE network IN $types AND receipt_key IS NOT NULL AND BINARY address<>BINARY LOWER(address)
                  AND receipt_key=SHA2(CONCAT(network,'|',address,'|',txid),256)");
        });
    }

    private static function hasWalletIndex($db): bool
    {
        return (bool)$db->getColumn("SELECT COUNT(*)=1 AND MIN(non_unique)=0 AND MIN(column_name)='active_address_key'
            FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='pre_bepusdt_account' AND index_name='uniq_bepusdt_active_addr'");
    }

    public static function migrated($db,?array $row=null): bool
    {
        $row=$row??self::row($db);
        return isset($row['free_accounts']) && self::hasWalletIndex($db)
            && (int)$db->getColumn("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='pre_bepusdt_account'
                AND column_name IN ('gateway_mode','revision','active_address_key')")===3
            && MerchantOperations::table($db,'bepusdt_address') && MerchantOperations::table($db,'bepusdt_platform_audit');
    }

    /** Internal row, never serialize this result. Take this lock before merchant rows during mutations. */
    public static function row($db,bool $share=false)
    {
        try {
            return $db->getRow('SELECT * FROM pre_bepusdt_platform WHERE id=1'.($share?' FOR SHARE':''))?:null;
        } catch (\PDOException $e) {
            if ($e->getCode()==='42S02') return null;
            throw $e;
        }
    }

    private static function locked($db): array
    {
        $row=$db->getRow('SELECT * FROM pre_bepusdt_platform WHERE id=1 FOR UPDATE');
        if (!$row) throw new \InvalidArgumentException('请先完成 BEpusdt 接入迁移');
        return $row;
    }

    public static function freeQuota($db,?array $row=null): int
    {
        // 旧库缺列、尚未完成归属回填或配置为零时继续使用原套餐。
        if ($row===null) {
            try {
                $row=$db->getRow('SELECT free_accounts FROM pre_bepusdt_platform WHERE id=1')?:[];
            } catch (\PDOException $e) {
                if (in_array($e->getCode(),['42S02','42S22'],true)) return 0;
                throw $e;
            }
        }
        $free=max(0,min(20,(int)($row['free_accounts']??0)));
        return $free && self::migrated($db,$row)?$free:0;
    }

    public static function parseFreeQuota($input): int
    {
        if ((!is_int($input) && !is_string($input)) || !preg_match('/\A(?:0|[1-9]|1[0-9]|20)\z/D',(string)$input)) {
            throw new \InvalidArgumentException('免费名额须为 0 至 20 的整数');
        }
        return (int)$input;
    }

    public static function saveFreeQuota($db,$inputQuota,string $actor): int
    {
        $quota=self::parseFreeQuota($inputQuota);
        return DbTransaction::run($db,static function() use ($db,$quota,$actor) {
            $row=self::locked($db);
            if (!self::migrated($db,$row)) throw new \InvalidArgumentException('请先完成 BEpusdt 接入迁移');
            $db->update('bepusdt_platform',['free_accounts'=>$quota,'updated_at'=>'NOW()'],['id'=>1]);
            self::audit($db,$actor,'保存免费名额','每个合格商户由 '.(int)$row['free_accounts'].' 个调整为 '.$quota.' 个');
            return $quota;
        });
    }

    private static function allowed(array $row,array $templates): array
    {
        $networks=json_decode($row['networks'],true)?:[];
        return array_values(array_filter($templates,static fn($template)=>in_array($template['type'],$networks,true)));
    }

    public static function publicStatus($db,array $conf,?array $row=null,?array $templates=null): array
    {
        $row=$row??self::row($db);
        $networks=[];
        if ($row && $row['enabled'] && $row['verified_at'] && $row['endpoint']!=='' && $row['secret']!=='') {
            $networks=self::allowed($row,$templates??BepusdtNetwork::available($db,$conf));
        }
        return ['enabled'=>(bool)$networks,'networks'=>$networks];
    }

    public static function isAvailable($db,array $conf,string $type,?array $row=null): bool
    {
        return in_array($type,array_column(self::publicStatus($db,$conf,$row)['networks'],'type'),true);
    }

    public static function requireAvailable($db,array $conf,string $type,?array $row=null): void
    {
        if (!self::isAvailable($db,$conf,$type,$row)) throw new \InvalidArgumentException('平台托管已暂停或该币种网络尚未开放');
    }

    /** Only used by the authenticated order creation, probe and test acceptance paths. */
    public static function credentials(array $row): array
    {
        $token=GatewaySecrets::decrypt($row['secret'],0,self::PURPOSE)['token'];
        return ['appurl'=>$row['endpoint'],'appkey'=>$token];
    }

    public static function adminStatus($db,array $conf): array
    {
        $row=self::row($db);
        $migrated=$row && self::migrated($db,$row);
        $templates=BepusdtNetwork::available($db,$conf);
        $audit=$migrated?$db->getAll('SELECT id,actor,action,detail,created_at FROM pre_bepusdt_platform_audit ORDER BY id DESC LIMIT 30'):[];
        foreach ($audit as &$entry) $entry['id']=(int)$entry['id'];
        return ['migrated'=>(bool)$migrated,'free_accounts'=>self::freeQuota($db,$row??[]),'configured'=>!empty($row['secret']) && !empty($row['endpoint']),
            'enabled'=>!empty($row['enabled']),'endpoint'=>$row['endpoint']??'','has_token'=>!empty($row['secret']),
            'networks'=>json_decode($row['networks']??'[]',true)?:[],'available_templates'=>$templates,
            'revision'=>(int)($row['revision']??0),'verified_at'=>$row['verified_at']??null,'last_error'=>$row['last_error']??null,
            'updated_at'=>$row['updated_at']??null,'audit'=>$audit];
    }

    private static function audit($db,string $actor,string $action,string $detail='')
    {
        return $db->insert('bepusdt_platform_audit',['actor'=>mb_substr($actor,0,100),'action'=>$action,'detail'=>$detail,'created_at'=>'NOW()']);
    }

    private static function networks($input): array
    {
        if (is_string($input)) $input=$input===''?[]:explode(',',$input);
        if (!is_array($input)) throw new \InvalidArgumentException('开放网络格式不正确');
        $selected=[];
        foreach ($input as $type) {
            if (!is_string($type) || !isset(BepusdtNetwork::TYPES[trim($type)])) throw new \InvalidArgumentException('不支持的开放币种或网络');
            $selected[trim($type)]=true;
        }
        return array_keys(array_intersect_key(BepusdtNetwork::TYPES,$selected));
    }

    /** Called under the platform write lock, shared by create() until its reservation commits. */
    private static function requireCompatiblePendingToken($db,string $endpoint,string $token): void
    {
        // The account may have changed mode or been archived. Only the original snapshot identifies the instance.
        // A signed expiry can still be followed by a paid callback signed with the original token.
        // Keyset pages bound the PDO buffer even on connections that default to buffered queries.
        $after='';
        do {
            $rows=$db->query("SELECT trade_no,uid,config_snapshot FROM pre_bepusdt_order
                WHERE trade_no>:after AND account_id>0 AND state IN ('creating','waiting','unknown','expired')
                ORDER BY trade_no LIMIT 128",[':after'=>$after]);
            $count=0;
            while ($row=$rows->fetch(\PDO::FETCH_ASSOC)) {
                $after=$row['trade_no'];
                ++$count;
                try {
                    $snapshot=GatewaySecrets::decrypt($row['config_snapshot'],$row['uid']);
                } catch (\Throwable $e) {
                    throw new \RuntimeException('无法核对在途订单 '.$after.' 的原网关，请检查收款主密钥和订单快照后重试。');
                }
                if (($snapshot['gateway_mode']??'self')!=='platform') continue;
                if (!is_string($snapshot['appurl']??null) || !is_string($snapshot['appkey']??null)) {
                    throw new \RuntimeException('在途托管订单 '.$after.' 的网关快照不完整，请先核对原始记录。');
                }
                if ($snapshot['appurl']===$endpoint && !hash_equals($snapshot['appkey'],$token)) {
                    throw new \InvalidArgumentException('目标网关仍有使用原 Token 的在途托管订单 '.$after.'。请先停用新单，核对过期订单的迟到付款与上游重发队列。需要换密时可切换至独立实例，让旧实例保留原 Token 处理回调。');
                }
            }
        } while ($count===128);
    }

    public static function save($db,array $input,string $actor): bool
    {
        $endpoint=GatewayHttp::endpoint($input['endpoint']??'');
        GatewayHttp::addresses(parse_url($endpoint,PHP_URL_HOST));
        $token=$input['token']??'';
        if (!is_string($token) || ($token!=='' && !preg_match('/\A[\x21-\x7e]{8,256}\z/D',$token))) throw new \InvalidArgumentException('请填写 8–256 位可见 ASCII Token');
        $networks=self::networks($input['networks']??[]);
        return DbTransaction::run($db,static function() use ($db,$actor,$endpoint,$token,$networks) {
            $row=self::locked($db);
            if ($token==='' && $row['secret']==='') throw new \InvalidArgumentException('首次保存必须填写 API Token');
            $newToken=$token!=='' && ($row['secret']==='' || !hash_equals(self::credentials($row)['appkey'],$token));
            $changed=$newToken || $row['endpoint']!==$endpoint;
            if ($changed) {
                $targetToken=$token!==''?$token:self::credentials($row)['appkey'];
                self::requireCompatiblePendingToken($db,$endpoint,$targetToken);
            }
            $fields=['endpoint'=>$endpoint,'networks'=>json_encode($networks),'updated_at'=>'NOW()'];
            if ($newToken) $fields['secret']=GatewaySecrets::encrypt(['token'=>$token],0,self::PURPOSE);
            $oldNetworks=json_decode($row['networks'],true)?:[];
            $revoked=array_values(array_diff(array_intersect(array_keys(BepusdtNetwork::TYPES),$oldNetworks),$networks));
            $available=array_column(BepusdtNetwork::available($db,$GLOBALS['conf']),'type');
            if ($changed || !array_intersect($networks,$available)) $fields['enabled']=0;
            if ($changed) {
                $fields+=['revision'=>(int)$row['revision']+1,'verified_at'=>null,'last_error'=>null];
                $db->exec("UPDATE pre_bepusdt_account SET tested_at=NULL,verified_at=NULL WHERE gateway_mode='platform' AND deleted_at IS NULL");
            } elseif ($revoked) {
                // Revocation also invalidates tests that might arrive after the network is reopened.
                $types="('".implode("','",$revoked)."')";
                $db->exec("UPDATE pre_bepusdt_account A JOIN pre_subchannel S ON S.id=A.id AND S.uid=A.uid JOIN pre_channel C ON C.id=S.channel JOIN pre_type T ON T.id=C.type SET A.revision=A.revision+1,A.tested_at=NULL,A.verified_at=NULL WHERE A.gateway_mode='platform' AND A.deleted_at IS NULL AND T.name IN $types");
            }
            $db->update('bepusdt_platform',$fields,['id'=>1]);
            self::audit($db,$actor,'保存配置',($changed?'网关凭据变更，已暂停并重置验收。':'').'开放网络 '.count($networks).' 项');
            return $changed;
        });
    }

    public static function probe($db,string $actor,?callable $clientFactory=null): void
    {
        [$row,$attempt]=DbTransaction::run($db,static function() use ($db,$actor) {
            $row=self::locked($db);
            if (!$row['secret']) throw new \InvalidArgumentException('请先保存平台网关配置');
            if ($db->getColumn("SELECT id FROM pre_bepusdt_platform_audit WHERE action='开始探测' AND created_at>DATE_SUB(NOW(),INTERVAL 15 SECOND) ORDER BY id DESC LIMIT 1")) {
                throw new \InvalidArgumentException('请稍等 15 秒再探测');
            }
            return [$row,self::audit($db,$actor,'开始探测')];
        });
        try {
            $credentials=self::credentials($row);
            $client=$clientFactory?$clientFactory($credentials):new BepusdtClient($credentials['appurl'],$credentials['appkey']);
            $ok=$client->probe()===true;
        } catch (\Throwable $e) { $ok=false; }
        $message='接口探测失败，请检查网关地址、证书及 Token';
        DbTransaction::run($db,static function() use ($db,$actor,$row,$attempt,$ok,$message) {
            $current=self::locked($db);
            $latest=$db->getColumn("SELECT MAX(id) FROM pre_bepusdt_platform_audit WHERE action='开始探测'");
            if ($current['revision']!==$row['revision'] || $current['secret']!==$row['secret'] || (int)$latest!==(int)$attempt) throw new \InvalidArgumentException('配置或探测请求已变更，请刷新核对');
            $fields=$ok?['verified_at'=>'NOW()','last_error'=>null]:['verified_at'=>null,'enabled'=>0,'last_error'=>$message];
            $db->update('bepusdt_platform',$fields+['updated_at'=>'NOW()'],['id'=>1,'revision'=>$row['revision'],'secret'=>$row['secret']]);
            self::audit($db,$actor,$ok?'探测通过':'探测失败',$ok?'':$message);
        });
        if (!$ok) throw new \RuntimeException($message);
    }

    public static function setEnabled($db,array $conf,bool $enabled,string $actor): void
    {
        DbTransaction::run($db,static function() use ($db,$conf,$enabled,$actor) {
            $row=self::locked($db);
            if ($enabled && (!$row['verified_at'] || !$row['endpoint'] || !$row['secret'] || !self::allowed($row,BepusdtNetwork::available($db,$conf)))) {
                throw new \InvalidArgumentException('请先探测通过并开放至少一个可用的币种网络');
            }
            $db->update('bepusdt_platform',['enabled'=>(int)$enabled,'updated_at'=>'NOW()'],['id'=>1]);
            self::audit($db,$actor,$enabled?'启用托管':'停用托管');
        });
    }
}
