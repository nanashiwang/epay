<?php
require __DIR__.'/merchant-operations.php';
$start=$checks;
$DB->insert('user',['uid'=>1003,'gid'=>0,'status'=>1,'pay'=>1,'key'=>'synthetic','money'=>0]);
$u=$DB->find('user','*',['uid'=>1003]);
check(lib\MerchantOnboarding::firstVisit($DB,$u,$conf),'new merchant receives guide');
check(!lib\MerchantOnboarding::firstVisit($DB,$u,[]),'legacy installation unchanged');
check(!lib\MerchantOnboarding::firstVisit($DB,array_replace($u,['account'=>'existing']),$conf),'configured settlement account unchanged');
$html=result(spawn(['page'=>'home','uid'=>1003]));check(str_contains($html,'你的开通进度') && !str_contains($html,"window.location.href='./completeinfo.php'"),'new merchant bypasses old settlement form');
order(['uid'=>1003]);check(!lib\MerchantOnboarding::firstVisit($DB,$u,$conf),'historical business merchant not auto migrated');
$html=result(spawn(['page'=>'onboarding','conf'=>['group_buy'=>0,'cert_force'=>1]]));check(str_contains($html,'套餐购买暂未开放') && str_contains($html,'检查实名认证'),'paused purchase and required certification explained');
$a=lib\MerchantOnboarding::progress($DB,1000);check(!$a['integrated'],'payment alone does not prove integration');
$DB->update('collection_account',['deleted_at'=>null,'verified_at'=>'NOW()'],['id'=>93]);
$a=lib\MerchantOnboarding::progress($DB,1000);check($a['nativeVerified']===1 && $a['tested']===0,'native credential verification never counts as paid test');
check(lib\MerchantOnboarding::progress($DB,1001)['nativeVerified']===0,'native verification progress is owner scoped');
$DB->insert('collection_notify',['uid'=>1000,'trade_no'=>$managed,'target'=>'https://example.invalid','success'=>1,'created_at'=>'NOW()']);
check(lib\MerchantOnboarding::progress($DB,1000)['integrated'],'business success proves integration');
check(!lib\MerchantOnboarding::progress($DB,1001)['integrated'],'progress owner isolation');
$DB->update('user',['endtime'=>date('Y-m-d H:i:s',time()-3600)],['uid'=>1000]);
check(!lib\MerchantOnboarding::progress($DB,1000)['policy']['active'],'expired entitlement stays inactive');
lib\BepusdtPlatform::saveFreeQuota($DB,12,'开通指南回归');
foreach ([1003,1000] as $merchant) {
    $guide=lib\MerchantOnboarding::progress($DB,$merchant);
    check($guide['bepusdt_free']===12 && $guide['bepusdt_eligible'] && $guide['bepusdt_active'] && !$guide['policy']['active'],'新商户和到期商户在开通指南使用站点权益');
    $view=lib\MerchantWorkspace::overview($DB,$merchant);
    check($view['bepusdt_active'] && $view['bepusdt_limit']===12 && $view['bepusdt_enabled']===0 && $view['bepusdt_used']===0,'工作台按实际稳定币用量展示');
}
$DB->update('user',['pay'=>2],['uid'=>1003]); $guide=lib\MerchantOnboarding::progress($DB,1003);
check(!$guide['bepusdt_active'] && !$guide['bepusdt_eligible'] && str_contains($guide['bepusdt_ineligible_reason'],'待审核'),'开通指南显示收款待审核');
lib\BepusdtPlatform::saveFreeQuota($DB,0,'开通指南回归');
check(!lib\MerchantOnboarding::progress($DB,1000)['bepusdt_active'],'关闭免费名额后原套餐到期状态生效');
echo 'Merchant onboarding: '.($checks-$start)." checks passed\n";
