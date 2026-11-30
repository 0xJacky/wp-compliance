<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';require '/var/www/html/wp-load.php';
use Compliance\{Moderation,Store};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}wp_set_current_user(1);global $wpdb;
$mode=$argv[1]??'';
if($mode==='create') {
 $post=wp_insert_post(['post_status'=>'draft','post_title'=>'复核按钮合成测试','meta_input'=>['_jyc_review_fixture'=>1]]);
 $comment=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'合成读者','comment_content'=>'正文合成 QQ 讨论，测试手动通过。','comment_approved'=>0]);
 $task=Moderation::enqueue('comment',$comment,'report');
 $result=['complete'=>true,'risk'=>'high','findings'=>[['field'=>'content','risk'=>'high','labels'=>[['label'=>'pt_to_contact','words'=>'QQ']]]]];
 $wpdb->update(Store::table('tasks'),['state'=>'done','result'=>wp_json_encode($result)],['id'=>$task]);echo wp_json_encode(['post'=>$post,'comment'=>$comment,'task'=>$task]);
} elseif($mode==='publish') {
 $post=(int)$argv[2];if((int)get_post_meta($post,'_jyc_review_fixture',true)!==1)exit(3);$wpdb->update($wpdb->posts,['post_status'=>'publish','comment_status'=>'open'],['ID'=>$post]);clean_post_cache($post);
} elseif($mode==='inspect') {
 $comment=(int)$argv[2];$task=(int)$argv[3];$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Store::table('tasks').' WHERE id=%d',$task));echo wp_json_encode(['status'=>get_comment($comment)->comment_approved,'name'=>get_comment($comment)->comment_author,'body'=>get_comment($comment)->comment_content,'result'=>json_decode($row->result,true)]);
} elseif($mode==='cleanup') {
 $post=(int)$argv[2];if((int)get_post_meta($post,'_jyc_review_fixture',true)!==1){exit(3);}
 foreach(get_comments(['post_id'=>$post,'status'=>'all']) as $comment) {$wpdb->delete(Store::table('tasks'),['kind'=>'comment','object_id'=>$comment->comment_ID]);wp_delete_comment($comment->comment_ID,true);}wp_delete_post($post,true);
}
