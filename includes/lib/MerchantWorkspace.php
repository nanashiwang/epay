<?php
namespace lib;

final class MerchantWorkspace
{
    public static function overview($db,$uid)
    {
        [$u,$g,$policy]=MerchantSubscription::current($db,$uid);
        $bepusdt=BepusdtAccount::entitlement($db,(int)$uid);
        $today=date('Y-m-d');
        $stats=$db->getRow('SELECT COUNT(*) paid_orders,COALESCE(SUM(money),0) amount FROM pre_order WHERE uid=:uid AND tid=0 AND status=1 AND date=:today',[':uid'=>$uid,':today'=>$today]);
        $pending=0;
        if (MerchantOperations::table($db,'collection_notify')) $pending=(int)$db->getColumn('SELECT COUNT(*) FROM pre_order O WHERE O.uid=:uid AND O.tid=0 AND O.status=1 AND O.notify<>0 AND '.CollectionNotify::scope(),[':uid'=>$uid]);
        $types=Channel::getTypes($uid,$u['gid']);
        $used=$policy['self_service']?MerchantChannel::count($db,$uid):max(0,$bepusdt['bepusdt_used']-$bepusdt['free_limit']);
        $notice=$policy['enabled']?MerchantOperations::reminder($u):null;
        if ($notice && $bepusdt['free_limit']>0 && $bepusdt['eligible']) {
            $notice['text']=$notice['stage']==='expired'?'付费套餐已到期。':'付费套餐将在 '.$notice['days'].' 天内到期。';
            $notice['text'].='USDT / USDC 可按站点免费名额使用。';
        }
        return ['user'=>$u,'group'=>$g,'policy'=>$policy,'stats'=>$stats,'pending'=>$pending,'types'=>$types,'used'=>$used,'notice'=>$notice,
            'bepusdt_free'=>$bepusdt['free_limit'],'bepusdt_used'=>$bepusdt['bepusdt_used'],'bepusdt_enabled'=>$bepusdt['bepusdt_enabled_used'],
            'bepusdt_limit'=>$bepusdt['enable_limit'],'bepusdt_active'=>$bepusdt['active'],'bepusdt_eligible'=>$bepusdt['eligible'],
            'bepusdt_ineligible_reason'=>$bepusdt['ineligible_reason']];
    }
}
