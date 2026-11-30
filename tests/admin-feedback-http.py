#!/usr/bin/env python3
"""Exercise administrator async operations on localhost only; never print credentials."""
import http.cookiejar,json,pathlib,re,subprocess,urllib.request,urllib.error,urllib.parse
from html.parser import HTMLParser
BASE='http://localhost:18082';ROOT=pathlib.Path(__file__).resolve().parents[1];DEV=ROOT/'dev'
if not (DEV/'compose.yaml').exists():DEV=ROOT
class Forms(HTMLParser):
 def __init__(self):super().__init__(convert_charrefs=True);self.forms=[];self.form=None;self.select=None;self.area=None
 def handle_starttag(self,tag,attrs):
  a=dict(attrs)
  if tag=='form':self.form={};return
  if self.form is None:return
  if tag=='input' and a.get('name'):
   if a.get('type') in ('checkbox','radio') and 'checked' not in a:return
   self.form[a['name']]=a.get('value','on' if a.get('type')=='checkbox' else '')
  elif tag=='select':self.select=a.get('name')
  elif tag=='option' and self.select:
   if self.select not in self.form or 'selected' in a:self.form[self.select]=a.get('value','')
  elif tag=='textarea':self.area=a.get('name');self.form[self.area]=''
 def handle_data(self,data):
  if self.form is not None and self.area:self.form[self.area]+=data
 def handle_endtag(self,tag):
  if tag=='form' and self.form is not None:self.forms.append(self.form);self.form=None
  elif tag=='select':self.select=None
  elif tag=='textarea':self.area=None

def php(code,*args):
 guard='require "wp-load.php";if(wp_get_environment_type()!=="local"||getenv("JYC_LOCAL_TEST")!=="1"){exit(2);}'
 return subprocess.run(['docker','compose','exec','-T','wordpress','php','-r',guard+code,*args],cwd=DEV,capture_output=True,text=True,check=True).stdout.strip()
def check(ok,label):
 if not ok:raise AssertionError(label)
 checks.append(label)
checks=[];jar=http.cookiejar.CookieJar();client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
def request(path,data=None,opener=client):
 req=urllib.request.Request(BASE+path,data=None if data is None else urllib.parse.urlencode(data,doseq=True).encode(),headers={'Referer':BASE+'/wp-admin/admin.php?page=compliance&tab=tasks'})
 try:r=opener.open(req,timeout=130)
 except urllib.error.HTTPError as e:r=e
 return r.status,r.read().decode(),r.geturl(),dict(r.headers)
def forms(html):p=Forms();p.feed(html);return p.forms
def form(operation,tab='tasks'):
 status,html,_,_=request('/wp-admin/admin.php?page=compliance&tab='+tab)
 return next(f for f in forms(html) if f.get('operation')==operation)
def action(f,**extra):
 status,body,_,headers=request('/wp-admin/admin-post.php',f|{'_jyc_async':'1'}|extra)
 return status,json.loads(body),headers
request('/wp-login.php');password=(pathlib.Path(__file__).parent/'admin-password').read_text().strip();status,html,url,_=request('/wp-login.php',{'log':'compliance_admin','pwd':password,'wp-submit':'Log In','redirect_to':BASE+'/wp-admin/','testcookie':'1'})
check(status==200 and '/wp-admin/' in url,'administrator sign-in succeeds')
saved=php('echo base64_encode(serialize(get_option("jyc_settings")));');vault=php('echo hash("sha256",serialize(get_option("jyc_secrets")));')
retry_state=php('global $wpdb;echo base64_encode(serialize($wpdb->get_results("SELECT id,state,tries,available FROM ".Compliance\\Store::table("tasks")." WHERE state=0x6572726f72",ARRAY_A)));')
try:
 php('$s=get_option("jyc_settings",[]);$s["queue_paused"]=true;update_option("jyc_settings",$s,false);')
 scan=form('scan');status,r,_=action(scan,_wpnonce='invalid');check(status==403 and not r['success'],'async mutation rejects an invalid nonce with a clear JSON error')
 before=int(php('global $wpdb;echo $wpdb->get_var("SELECT COUNT(*) FROM ".Compliance\\Store::table("tasks"));'))
 status,r,h=action(scan,status='error',tasks_page='99');check(status==200 and r['success'] and r['data']['type']=='success','scan returns an explicit success response')
 after=int(php('global $wpdb;echo $wpdb->get_var("SELECT COUNT(*) FROM ".Compliance\\Store::table("tasks"));'))
 check(('新增 '+str(after-before)+' 条') in r['data']['message'] if after>before else '无新增任务' in r['data']['message'],'scan reports actual newly created tasks instead of counting existing tasks as new')
 check('status=all' in r['data']['url'] and 'tasks_page=1' in r['data']['url'],'scan returns to the first unfiltered task page')
 check('jyc-queue-summary' in r['data']['html'] and '后台检查已暂停' in r['data']['html'],'scan response includes current list and queue status')
 check('no-cache' in h.get('Cache-Control',''),'async mutation response cannot be cached')
 status,r,_=action(scan);check(r['success'] and '无新增任务' in r['data']['message'],'repeated scan clearly reports that existing checks are reused')
 snapshot=scan|{'action':'jyc_admin_snapshot','tab':'tasks'};snapshot.pop('operation',None)
 digest_code='global $wpdb;echo hash("sha256",serialize([$wpdb->get_results("SELECT * FROM ".Compliance\\Store::table("tasks"),ARRAY_A),get_option("jyc_mock_calls"),get_option("jyc_settings"),get_option("jyc_secrets")]));'
 before=php(digest_code);status,body,_,_=request('/wp-admin/admin-ajax.php',snapshot);r=json.loads(body)
 check(status==200 and r['success'] and 'html' in r['data'] and 'version' in r['data'],'authorized polling returns a versioned administrator fragment')
 check(before==php(digest_code),'polling neither modifies tasks nor invokes a cloud provider')
 status,body,_,_=request('/wp-admin/admin-ajax.php',snapshot|{'version':r['data']['version']});same=json.loads(body)
 check(status==200 and same['success'] and 'html' not in same['data'] and same['data']['version']==r['data']['version'],'polling with the current version returns no page markup')
 status,body,_,_=request('/wp-admin/admin-ajax.php',snapshot|{'_wpnonce':'bad'});check(status==403 and not json.loads(body)['success'],'polling rejects an invalid nonce')
 status,body,_,_=request('/wp-admin/admin-ajax.php',snapshot,urllib.request.build_opener());check('jyc-content-cell' not in body and 'html' not in body,'guest polling does not disclose report contents')
 status,r,_=action(form('work'));check(status==400 and not r['success'] and '已暂停' in r['data']['message'],'immediate work reports paused state instead of a misleading zero-task success')
 status,r,_=action(form('dispose'));check(status==400 and not r['success'] and '请选择' in r['data']['message'] and 'html' not in r['data'],'invalid bulk action returns a visible error and preserves the current form')
 status,r,_=action(form('unlink','phones'),user_id='0',reason='');check(status==400 and not r['success'],'invalid unlink returns a clear failure response')
 status,r,_=action(form('retry'));check(status==200 and r['success'] and '失败任务' in r['data']['message'],'retry provides outcome-specific feedback')
 settings=form('settings','settings');status,r,_=action(settings,sms_daily_limit='0',keywords='异步分项保存本地测试');check(status==200 and r['success'] and r['data']['type']=='warning','partial settings save is distinguished from complete success')
 check('aria-invalid="true"' in r['data']['html'] and 'jyc-error-sms_daily_limit' in r['data']['html'],'partial-save response includes accessible field errors')
 check('异步分项保存本地测试' in r['data']['html'],'valid settings persist despite another invalid field')
 check(php('echo hash("sha256",serialize(get_option("jyc_secrets")));')==vault,'asynchronous saves preserve blank credential ciphertext')
 status,r,_=action(form('settings','settings'));check(r['success'] and r['data']['message']=='设置已保存。','normal settings save uses the concise success message')
 status,r,_=action(form('bump_rules'));check(r['success'] and '策略版本' in r['data']['message'],'policy update returns explicit feedback')
 native=form('scan');native['operation']='unknown';status,body,url,_=request('/wp-admin/admin-post.php',native);check(status==200 and 'notice-error' in body and '未知操作' in body,'ordinary non-JavaScript form fallback displays operation errors with the correct severity')
 status,body,_,h=request('/wp-admin/admin-post.php?action=jyc_export&_wpnonce='+urllib.parse.quote(scan['_wpnonce']));check('attachment' not in h.get('Content-Disposition','') and '"tasks"' not in body,'the full report export has been removed')
finally:
 php('update_option("jyc_settings",unserialize(base64_decode($argv[1])),false);delete_transient("jyc_settings_feedback_1");global $wpdb;foreach(unserialize(base64_decode($argv[2])) as $r){$id=$r["id"];unset($r["id"]);$wpdb->update(Compliance\\Store::table("tasks"),$r,["id"=>$id]);}',saved,retry_state)
print(json.dumps({'passed':len(checks),'tests':checks},ensure_ascii=False,indent=2))
