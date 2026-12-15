<?php
namespace lib;

// Loaded only by isolated test processes. All requests terminate in memory.
if (!defined('IN_CRONLITE') || !(PHP_SAPI==='cli' || defined('BEPUSDT_LOOPBACK_TEST'))) exit;
function dns_get_record($host,$type) {
    return str_ends_with($host,'.invalid')?[['ip'=>'8.8.8.8']]:[];
}
function curl_init($url) { return (object)['url'=>$url,'options'=>[]]; }
function curl_setopt_array($ch,$options) { $ch->options=$options; return true; }
function curl_getinfo($ch,$info) { return [CURLINFO_PRIMARY_IP=>'8.8.8.8',CURLINFO_HTTP_CODE=>200,CURLINFO_TOTAL_TIME=>0.001][$info]; }
function curl_errno($ch) { return 0; }
function curl_close($ch) {}
function curl_exec($ch) {
    $parts=parse_url($ch->url);
    $path=$parts['path'];
    if ($parts['host']==='example.invalid' && $path==='/notify') {
        parse_str($parts['query'],$query);
        $key=$GLOBALS['DB']->findColumn('user','`key`',['uid'=>$query['pid']]);
        $body=Payment::verifySign($query,$key,null)?'success':'fail';
    } else {
        $fixture=json_decode(file_get_contents(getenv('EPAY_TEST_WIRE_STATE')),true,16,JSON_THROW_ON_ERROR);
        if (!isset($fixture[$parts['host']])) throw new \LogicException('Unexpected fixture destination');
        $state=$fixture[$parts['host']];
        $params=json_decode($ch->options[CURLOPT_POSTFIELDS],true,32,JSON_THROW_ON_ERROR);
        if ($path==='/api/v1/pay/notify') {
            $body=BepusdtClient::verify($params,$state['key'])?'ok':'fail';
        } elseif ($path==='/api/v1/order/create-transaction') {
            if (!BepusdtClient::verify($params,$state['key']) || empty($params['address'])) throw new \LogicException('Expected signed, address-bound create');
            // Hold this one synthetic upstream reply while another PHP process attempts rotation.
            if ($gate=getenv('EPAY_TEST_CREATE_GATE')) {
                $db=$GLOBALS['DB'];
                if ((int)$db->getColumn('SELECT GET_LOCK(:gate,10)',[':gate'=>$gate])!==1) throw new \LogicException('Test checkout synchronization timed out');
                $db->getColumn('SELECT RELEASE_LOCK(:gate)',[':gate'=>$gate]);
            }
            $data=['order_id'=>$params['order_id'],'trade_id'=>'be-'.$params['order_id'],'fiat'=>'CNY','trade_type'=>$params['trade_type'],'amount'=>$params['amount'],'status'=>1,
                'token'=>$state['reply_address']??BepusdtNetwork::receiptAddress($params['trade_type'],$params['address']),'actual_amount'=>'0.14','expiration_time'=>1200,
                'payment_url'=>'https://'.$parts['host'].'/pay/'.$params['order_id']];
            $body=json_encode(['status_code'=>200,'data'=>$data]);
        } elseif ($path==='/api/v1/pay/info' && isset($state['inspect']) && $params===['trade_id'=>$state['inspect']['trade_id']]) {
            $body=json_encode(['status_code'=>200,'data'=>$state['inspect']]);
        } else throw new \LogicException('Unexpected fixture protocol request');
    }
    ($ch->options[CURLOPT_WRITEFUNCTION])($ch,$body);
    return true;
}
