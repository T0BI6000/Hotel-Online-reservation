<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/paymongo_checkout.php';
$checks=0;
function gatewayCheck(bool $condition,string $label):void{global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);$checks++;echo "PASS: $label\n";}
function gatewayReject(callable $call,string $label):void{$ok=false;try{$call();}catch(RuntimeException $e){$ok=true;}gatewayCheck($ok,$label);}
function checkoutFixture():array{return ['data'=>['id'=>'cs_qa123','type'=>'checkout_session','attributes'=>['status'=>'active','checkout_url'=>'https://checkout.paymongo.com/cs_qa123','payments'=>[]]]];}
$fixture=checkoutFixture();
$request=fn($method,$path,$payload)=>$fixture;
gatewayCheck(paymongoCreateCheckout(['data'=>['attributes'=>[]]],$request)===$fixture,'Create checkout accepts validated provider response');
gatewayCheck(paymongoFetchCheckout('cs_qa123',$request)===$fixture,'Retrieve checkout matches reservation session');
gatewayCheck(paymongoCheckoutContinuation($fixture,'cs_qa123')==='https://checkout.paymongo.com/cs_qa123','Unpaid checkout resumes hosted payment');
foreach(['http://checkout.paymongo.com/a','https://evil.example/a','https://evilpaymongo.com/a','https://paymongo.com.evil.example/a','//checkout.paymongo.com/a','javascript:alert(1)','https://user:pass@checkout.paymongo.com/a','https://checkout.paymongo.com:444/a'] as $url) gatewayReject(fn()=>paymongoHostedUrl($url),'Unsafe checkout URL rejected: '.$url);
gatewayReject(fn()=>paymongoFetchCheckout('../other',$request),'Malformed checkout identifier rejected');
gatewayReject(fn()=>paymongoFetchCheckout('cs_different',$request),'Wrong reservation checkout rejected');
$bad=$fixture;$bad['data']['type']='payment';gatewayReject(fn()=>paymongoCreateCheckout([],fn()=>$bad),'Incorrect create response type rejected');
$bad=$fixture;$bad['data']['attributes']['checkout_url']='https://evil.example';gatewayReject(fn()=>paymongoCreateCheckout([],fn()=>$bad),'Create cannot return an external payment site');
$paid=$fixture;$paid['data']['attributes']['payments']=[['id'=>'pay_qa123','attributes'=>['status'=>'paid','amount'=>120000,'currency'=>'PHP','source'=>['type'=>'gcash']]]];
gatewayCheck(paymongoCheckoutContinuation($paid,'cs_qa123')===null,'Received payment returns to reconciliation instead of charging again');
gatewayCheck(paymongoPaidPayment($paid,'cs_qa123',120000)['id']==='pay_qa123','Paid amount/currency/session accepted after provider confirmation');
gatewayReject(fn()=>paymongoPaidPayment($paid,'cs_qa123',100),'Mismatched payment amount rejected');
gatewayReject(fn()=>paymongoPaidPayment($paid,'cs_other',120000),'Payment cannot confirm a different checkout');
$bad=$paid;$bad['data']['attributes']['payments'][0]['attributes']['currency']='USD';gatewayReject(fn()=>paymongoPaidPayment($bad,'cs_qa123',120000),'Wrong currency rejected');
$bad=$paid;$bad['data']['attributes']['payments'][0]['attributes']['refunds']=[['id'=>'refund_1']];gatewayReject(fn()=>paymongoPaidPayment($bad,'cs_qa123',120000),'Refunded provider payment rejected');
$bad=$paid;$bad['data']['attributes']['payments'][0]['attributes']['disputed']=true;gatewayReject(fn()=>paymongoPaidPayment($bad,'cs_qa123',120000),'Disputed provider payment rejected');
gatewayReject(fn()=>paymongoPaidPayment($fixture,'cs_qa123',120000),'Unpaid checkout cannot manufacture payment');
foreach(['processing','succeeded'] as $state){$pending=$fixture;$pending['data']['attributes']['payment_intent']['attributes']['status']=$state;gatewayCheck(paymongoCheckoutContinuation($pending,'cs_qa123')===null,"$state intent goes to status instead of charging again");}
$expired=$fixture;$expired['data']['attributes']['status']='expired';gatewayReject(fn()=>paymongoCheckoutContinuation($expired,'cs_qa123'),'Expired checkout requires hotel assistance');
echo "$checks gateway checks passed. No network calls made.\n";
