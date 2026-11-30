# Real local HTTP requests; fixtures are confined to the local test WordPress.
exec((__import__('pathlib').Path(__file__).parent/'review-approval-http.py').read_text().split("f=php('create')")[0])
import re
f=php('create')
try:
 request('/wp-login.php');request('/wp-login.php',{'log':'compliance_admin','pwd':(pathlib.Path(__file__).parent/'admin-password').read_text().strip(),'redirect_to':BASE+'/wp-admin/','testcookie':'1'})
 status,html=request('/wp-admin/edit-comments.php?p='+str(f['post']))
 check(status==200 and 'jyc-native-shell' in html and 'data-jyc-native-open' in html,'native comment list loads shared review shell and inline opener')
 check('jycAdmin' in html and 'jycImages' in html,'native screen loads shared administrator and image editor assets')
 nonce=re.search(r'"nonce":"([^"\\]+)"',html.split('var jycAdmin =',1)[1]).group(1)
 payload={'action':'jyc_native_review','kind':'comment','object_id':f['comment'],'_wpnonce':nonce}
 status,body=request('/wp-admin/admin-ajax.php',payload|{'_wpnonce':'invalid'})
 check(status==403 and not json.loads(body)['success'],'native report endpoint rejects invalid verification')
 status,body=request('/wp-admin/admin-ajax.php',payload,opener=urllib.request.build_opener())
 check('复核这条评论' not in body,'signed-out visitors cannot read review data')
 status,body=request('/wp-admin/admin-ajax.php',payload);response=json.loads(body)['data']
 check('建议暂不发布' in response['summary'] and '复核这条评论' in response['dialog'],'unresolved risk is shown and shared dialog is fetched inline')
 check('疑似包含联系方式或引流信息' in response['dialog'] and '手动通过并公开' in response['dialog'],'native modal has actual finding reasons and explicit manual approval')
 check('jyc-item-open' not in response['dialog'],'lazy native payload contains only the shared modal without task table action buttons')
 p=Parser();p.feed(response['dialog']);form=next(x for x in p.forms if x['fields'].get('intent')=='approve')
 status,body=request('/wp-admin/admin-post.php',form['fields']|{'_jyc_async':'1','_jyc_native':'1','reason':'','p':f['post'],'comments_listing':'all'});response=json.loads(body)['data'];data=response['native']
 check(status==200 and 'html' not in response and data['comment_status']=='approved','native approval returns inline data without redirect or plugin table replacement')
 check('已人工批准' in data['summary'] and '建议暂不发布' not in data['summary'],'human approval replaces the contradictory machine risk badge')
 check('疑似包含联系方式' in data['summary'] and 'pt_to_contact' in data['summary'],'original machine causes and raw evidence remain available in details')
 check('approved' in data['row'] and 'unapprovecomment' in data['row'] and 'data-jyc-native-open' in data['row'],'WordPress itself renders the refreshed row and correct core actions')
 check('column-response' not in data['row'] and data['counts']['approved']==1 and data['counts']['moderated']==0,'post-filtered row retains its column layout and refreshed counts')
 check('确认已复核' in data['dialog'] and '当前状态：已公开' in data['dialog'],'open review is refreshed to the current published state')
 # Native WordPress AJAX transitions must also record an actual human approval.
 core_nonce=re.search(r'action=unapprovecomment.*?_wpnonce=([a-zA-Z0-9]+)',data['row']).group(1)
 status,body=request('/wp-admin/admin-ajax.php',{'action':'dim-comment','id':f['comment'],'new':'unapproved','_ajax_nonce':core_nonce})
 check(php('inspect',f['comment'],f['task'])['status']=='0','core unapproval continues to work after inline plugin handling')
 status,body=request('/wp-admin/admin-ajax.php',payload);held=json.loads(body)['data']['summary']
 check('待人工审核' in held and 'jyc-badge-success' not in held,'withdrawn approval does not retain an active approved badge')
 status,body=request('/wp-admin/admin-ajax.php',{'action':'dim-comment','id':f['comment'],'new':'approved','_ajax_nonce':core_nonce})
 after=php('inspect',f['comment'],f['task'])
 check(after['status']=='1' and after['result']['manual'].get('source')=='wordpress','core AJAX approval is recorded as an explicit WordPress human decision')
 status,body=request('/wp-admin/admin-ajax.php',payload);data=json.loads(body)['data']
 check('已人工批准' in data['summary'] and '建议暂不发布' not in data['summary'],'native AJAX refresh reads authoritative human approval rather than the old risk recommendation')
 status,body=request('/wp-admin/admin-ajax.php',payload|{'kind':'user'})
 check(status==400 and not json.loads(body)['success'],'unsupported object kinds are rejected')
 print(json.dumps({'passed':len(checks),'tests':checks},ensure_ascii=False,indent=2))
finally:php('cleanup',f['post'])
