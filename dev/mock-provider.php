<?php
/** Local integration fixtures only. Never ship in the installable plugin. */
defined('ABSPATH') || exit;
if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {return;}
// Local fixture: let browser tests observe in-flight button locking without real cloud calls.
add_action('admin_post_jyc_action',static function() {
    $delay=(int)get_transient('jyc_mock_admin_delay');
    if($delay>0) {usleep(min(3000,$delay)*1000);}
},0);
add_filter('pre_wp_mail',static fn()=>true);
add_filter('pre_http_request',static function($pre,$args,$url) {
    $host=wp_parse_url($url,PHP_URL_HOST);
    $response=static fn($body,$code=200)=>['headers'=>[],'body'=>wp_json_encode($body),'response'=>['code'=>$code,'message'=>'OK'],'cookies'=>[]];
    if($host==='oss-cip-shanghai.oss-cn-shanghai.aliyuncs.com') {
        $object=ltrim(wp_parse_url($url,PHP_URL_PATH),'/');
        set_transient('jyc_mock_image_'.hash('sha256',$object),base64_encode($args['body']),3600);
        return $response([]);
    }
    if(!in_array($host,['dypnsapi.aliyuncs.com','green-cip.cn-shanghai.aliyuncs.com'],true)) {
        return new WP_Error('local_network_blocked','本地测试禁止向未配置的外部服务请求。');
    }
    parse_str($args['body']??'',$params);
    $signature=$params['Signature']??'';unset($params['Signature']);ksort($params);
    $expected=base64_encode(hash_hmac('sha1','POST&%2F&'.rawurlencode(http_build_query($params,'','&',PHP_QUERY_RFC3986)),'local-fixture-secret&',true));
    if(!hash_equals($expected,$signature)) {return $response(['Code'=>'InvalidSignature','Success'=>false]);}
    update_option('jyc_mock_calls',(int)get_option('jyc_mock_calls',0)+1,false);
    $action=$params['Action']??'';
    if($action==='SendSmsVerifyCode') {return $response(['Code'=>'OK','Success'=>true,'Model'=>['OutId'=>$params['OutId']],'RequestId'=>'mock-send']);}
    if($action==='CheckSmsVerifyCode') {return $response(['Code'=>'OK','Success'=>true,'Model'=>['VerifyResult'=>$params['VerifyCode']==='654321'?'PASS':'UNKNOWN'],'RequestId'=>'mock-check']);}
    if($action==='DescribeUploadToken') {return $response(['Code'=>200,'Data'=>['AccessKeyId'=>'mock-sts-id','AccessKeySecret'=>'mock-sts-secret','SecurityToken'=>'mock-token','FileNamePrefix'=>'upload/test/','OssInternetEndPoint'=>'https://oss-cn-shanghai.aliyuncs.com','BucketName'=>'oss-cip-shanghai','Expiration'=>time()+600]]);}
    $input=json_decode($params['ServiceParameters']??'{}',true);
    if($action==='TextModerationPlus') {
        $delay=(int)get_transient('jyc_mock_worker_delay');
        if($delay>0) {
            file_put_contents('/tmp/jyc-pool-test-calls.jsonl',wp_json_encode(['data_id'=>$input['dataId']??'','pid'=>getmypid()])."\n",FILE_APPEND|LOCK_EX);
            usleep(min(1000,$delay)*1000);
        }
        $content=$input['content']??'';
        if(str_contains($content,'JYC_ERROR')) {return new WP_Error('mock_timeout','fixture timeout');}
        if(str_contains($content,'JYC_INCOMPLETE')) {return $response(['Code'=>200,'Data'=>[]]);}
        $risk=str_contains($content,'JYC_BLOCK')?'high':(str_contains($content,'JYC_REVIEW')?'medium':'none');
        return $response(['Code'=>200,'Data'=>['RiskLevel'=>$risk,'Result'=>[['Label'=>$risk==='none'?'nonLabel':'fixture_risk','Confidence'=>$risk==='none'?0:99,'RiskWords'=>$risk==='none'?'':'JYC_BLOCK']]],'RequestId'=>'mock-text']);
    }
    if($action==='ImageModeration') {
        $bytes=base64_decode((string)get_transient('jyc_mock_image_'.hash('sha256',$input['ossObjectName']??'')));
        // Re-encoded parts (slices, frames, converted HEIC) keep no byte markers: pure red pixels
        // stand for a risky picture and pure blue pixels for risky text.
        $colors=[];
        try {$probe=new Imagick();$probe->readImageBlob($bytes);foreach($probe->getImageHistogram() as $pixel){$c=$pixel->getColor();if($c['r']>=230&&$c['g']<=30&&$c['b']<=30){$colors['red']=true;}if($c['b']>=230&&$c['r']<=30&&$c['g']<=30){$colors['blue']=true;}}$probe->clear();} catch (Throwable $e) {}
        if(isset($colors['red'])) {$bytes.='JYC_BLOCK_IMAGE';}
        if(isset($colors['blue'])) {$bytes.='JYC_OCR_BLOCK';}
        file_put_contents('/tmp/jyc-mock-image-calls.log',($params['Service']??'').' '.($input['dataId']??'')."\n",FILE_APPEND|LOCK_EX);
        // Real generalOcr answers an image without text with nonLabel and no Ext.
        if(($params['Service']??'')==='generalOcr' && str_contains($bytes,'JYC_OCR_NONE')) {return $response(['Code'=>200,'Data'=>['DataId'=>'mock','RiskLevel'=>'none','Result'=>[['Label'=>'nonLabel','Confidence'=>0]]],'RequestId'=>'mock-ocr-none']);}
        if(($params['Service']??'')==='generalOcr' && str_contains($bytes,'JYC_OCR_TRUNCATED')) {return $response(['Code'=>200,'Data'=>['DataId'=>'mock','RiskLevel'=>'none'],'RequestId'=>'mock-ocr-truncated']);}
        if(($params['Service']??'')==='generalOcr') {return $response(['Code'=>200,'Data'=>['Ext'=>['OcrResult'=>[['Text'=>str_contains($bytes,'JYC_OCR_BLOCK')?'JYC_BLOCK':'图片测试文字']]]],'RequestId'=>'mock-ocr']);}
        // Like the real service, a clean image answers with a nonLabel entry.
        $risky=str_contains($bytes,'JYC_BLOCK_IMAGE');
        return $response(['Code'=>200,'Data'=>['RiskLevel'=>$risky?'high':'none','Result'=>$risky?[]:[['Label'=>'nonLabel','RiskLevel'=>'none','Description'=>'未检测出风险']]],'RequestId'=>'mock-image']);
    }
    return $response(['Code'=>'UnsupportedAction']);
},10,3);

// Local-only compatibility fixture for themes that embed the native login form.
add_action('template_redirect',static function() {
    if(($_GET['jyc_frame_demo']??'')!=='1') {return;}
    nocache_headers();
    echo '<!doctype html><html><head><meta charset="utf-8"><title>本地内嵌登录兼容测试</title>';
    wp_head();
    echo '</head><body><main style="max-width:900px;margin:32px auto"><h1>本地内嵌登录兼容测试</h1><p>在内嵌登录框点击“手机号登录”，弹窗应显示在整个页面。</p><iframe title="本地主题登录窗口" width="440" height="540" src="'.esc_url(site_url('wp-login.php','login')).'"></iframe></main>';
    wp_footer();echo '</body></html>';exit;
});

// Local-only fixture for custom comment markup, matching the production theme's IDs.
add_action('template_redirect',static function() {
    if(($_GET['jyc_comment_demo']??'')!=='1') {return;}
    nocache_headers();echo '<!doctype html><html><head><meta charset="utf-8"><title>本地自定义评论兼容测试</title>';wp_head();
    echo '</head><body><main style="max-width:760px;margin:40px auto"><h1>本地自定义评论兼容测试</h1><div id="respond"><form id="commentform" method="post" action="'.esc_url(site_url('wp-comments-post.php')).'">';
    if(!is_user_logged_in()) {echo '<label>昵称 <input id="author" name="author" type="text"></label><label>邮箱 <input id="email" name="email" type="email"></label>';}
    else {echo '<p>当前账号：'.esc_html(wp_get_current_user()->display_name).'</p>';}
    echo '<label for="comment">评论草稿</label><textarea id="comment" name="comment" rows="5" style="display:block;width:100%"></textarea><input type="hidden" name="comment_post_ID" value="92"><input type="hidden" name="comment_parent" value="0"><input type="submit" name="submit" value="提交评论"></form></div></main>';wp_footer();echo '</body></html>';exit;
});
