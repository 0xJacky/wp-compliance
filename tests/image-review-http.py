import subprocess,json,pathlib,urllib.request,urllib.parse,urllib.error,http.cookiejar,re
ROOT=pathlib.Path(__file__).resolve().parents[1];DEV=ROOT/'dev';BASE='http://localhost:18082';checks=[]
def fixture(action='inspect'):
 r=subprocess.run(['docker','compose','exec','-T','--user','www-data','wordpress','php','/tests/image-review-fixture.php',action],cwd=DEV,capture_output=True,text=True,check=True);return json.loads(r.stdout)
def check(ok,name):
 if not ok:raise AssertionError(name)
 checks.append(name)
c=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def req(path,data=None):
 try:r=c.open(urllib.request.Request(BASE+path,data=urllib.parse.urlencode(data).encode() if data else None),timeout=30)
 except urllib.error.HTTPError as e:r=e
 return r.status,r.read().decode()
req('/wp-login.php');req('/wp-login.php',{'log':'compliance_admin','pwd':(pathlib.Path(__file__).parent/'admin-password').read_text().strip(),'testcookie':'1','redirect_to':BASE+'/wp-admin/'})
f=fixture();status,html=req('/wp-admin/admin.php?page=compliance&tab=tasks&view=all');images=json.loads(re.search(r'var jycImages\s*=\s*(\{.*?\});',html)[1]);admin=json.loads(re.search(r'var jycAdmin\s*=\s*(\{.*?\});',html)[1]);nonce=images['nonce'];aid=f['attachments'][0]
_,raw=req('/wp-admin/admin-ajax.php',{'action':'jyc_image_load','nonce':nonce,'id':aid,'review_task':f['task']});loaded=json.loads(raw);check(loaded['success'] and bool(loaded['data']['review_context']),'editor load returns a version-bound review context');d=loaded['data'];ctx=d['review_context'];payload={'action':'jyc_image_save','nonce':nonce,'id':aid,'revision':d['revision'],'boxes':json.dumps([{'x':.1,'y':.1,'w':.2,'h':.15,'mode':'solid'}]),'reason':'','review_task':ctx['task_id'],'review_fingerprint':ctx['fingerprint'],'review_nonce':ctx['nonce']}
for change,name in [({'review_nonce':'bad'},'invalid image review context nonce is rejected'),({'review_fingerprint':'0'*64},'stale image review context fingerprint is rejected'),({'id':f['attachments'][1]},'a different image cannot reuse the source revision')]:
 code,raw=req('/wp-admin/admin-ajax.php',payload|change);check(code==400 and not json.loads(raw)['success'] and fixture()['source_hash']==f['source_hash'],name)
code,raw=req('/wp-admin/admin-ajax.php',payload);saved=json.loads(raw);check(code==200 and saved['success'],'actual image save succeeds with a valid review context');review=saved['data']['review'];after=fixture();check(after['current_task']==review['task_id'] and after['fingerprint']==review['fingerprint'] and after['fingerprint']!=f['fingerprint'],'save returns the review target for the new content version');check(after['task_state']=='queued' and not (after['result'] or {}).get('complete'),'image save keeps automatic reinspection queued rather than faking machine completion');
primary={'action':'jyc_action','operation':'review_item','_jyc_async':'1','_wpnonce':admin['nonce'],'task_id':review['task_id'],'fingerprint':review['fingerprint'],'intent':'acknowledge','reason':''}
for change,name in [({'image_review_ticket':'bad'},'forged image review ticket is rejected'),({'image_review_ticket':review['ticket'],'intent':'hide'},'image ticket does not permit unrelated disposition actions')]:
 code,raw=req('/wp-admin/admin-post.php',primary|change);check(code==400 and not json.loads(raw)['success'],name)
code,raw=req('/wp-admin/admin-post.php',primary);check(code==200 and json.loads(raw)['success'],'a pending check bound to the current fingerprint can be reviewed without an image ticket')
code,raw=req('/wp-admin/admin-post.php',primary|{'image_review_ticket':review['ticket']});confirmed=json.loads(raw);check(code==200 and confirmed['success'],'image save may be followed immediately by real administrator confirmation');after=fixture();check(after['result']['manual']['action']=='acknowledge' and after['result']['manual']['resolved'] and after['post_status']=='draft','manual decision is on the edited fingerprint and does not publish hidden content');
fixture('change');code,raw=req('/wp-admin/admin-post.php',primary|{'image_review_ticket':review['ticket'],'intent':'approve'});check(code==400 and not json.loads(raw)['success'] and fixture()['post_status']=='draft','old image ticket cannot approve content changed after saving')
print(json.dumps({'passed':len(checks),'tests':checks},ensure_ascii=False,indent=2))
