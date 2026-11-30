import pathlib,subprocess,json,urllib.request,urllib.parse,http.cookiejar,urllib.error
from html.parser import HTMLParser
BASE='http://localhost:18082';ROOT=pathlib.Path(__file__).resolve().parents[1];DEV=ROOT/'dev' if (ROOT/'dev/compose.yaml').exists() else ROOT;checks=[]
def php(*args):
 r=subprocess.run(['docker','compose','exec','-T','wordpress','php','/tests/review-approval-fixture.php',*map(str,args)],cwd=DEV,capture_output=True,text=True,check=True)
 return json.loads(r.stdout) if r.stdout else None
def check(ok,name):
 if not ok:raise AssertionError(name)
 checks.append(name)
class Parser(HTMLParser):
 def __init__(self):super().__init__(convert_charrefs=True);self.forms=[];self.form=None
 def handle_starttag(self,tag,attrs):
  a=dict(attrs)
  if tag=='form':self.form={'fields':{},'inputs':[]}
  elif self.form is not None and tag=='input' and a.get('name'):
   self.form['fields'][a['name']]=a.get('value','');self.form['inputs'].append(a)
 def handle_endtag(self,tag):
  if tag=='form' and self.form is not None:self.forms.append(self.form);self.form=None
jar=http.cookiejar.CookieJar();client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
def request(path,data=None,opener=client):
 req=urllib.request.Request(BASE+path,data=urllib.parse.urlencode(data).encode() if data is not None else None)
 try:r=opener.open(req,timeout=30)
 except urllib.error.HTTPError as e:r=e
 return r.status,r.read().decode()
f=php('create')
try:
 request('/wp-login.php');request('/wp-login.php',{'log':'compliance_admin','pwd':(pathlib.Path(__file__).parent/'admin-password').read_text().strip(),'redirect_to':BASE+'/wp-admin/','testcookie':'1'})
 status,html=request('/wp-admin/admin.php?page=compliance&tab=tasks&view=all');p=Parser();p.feed(html)
 form=next(x for x in p.forms if x['fields'].get('task_id')==str(f['task']) and x['fields'].get('intent')=='approve')
 dialog=html.split('id="jyc-item-'+str(f['task'])+'"',1)[1].split('</dialog>',1)[0]
 check('审核原因' in dialog and '疑似包含联系方式或引流信息' in dialog and '提示内容：QQ' in dialog,'modal shows the actual body/contact reason and matching evidence')
 check('<details class="jyc-name-tools"><summary>修改署名（可选）' in dialog,'body-only findings keep optional name editing collapsed')
 check('手动通过并公开' in dialog and dialog.index('手动通过并公开')<dialog.index('修改署名（可选）'),'direct approval is visible before optional editing tools')
 check('required' not in next(x for x in form['inputs'] if x['name']=='reason'),'approval note is optional')
 data=form['fields']|{'_jyc_async':'1','reason':'','view':'issues','tasks_page':'99'}
 status,body=request('/wp-admin/admin-post.php',data|{'_wpnonce':'invalid'})
 check(status==403 and not json.loads(body)['success'],'approval still rejects invalid page verification')
 before=php('inspect',f['comment'],f['task']);check(before['status']=='0','invalid request leaves the comment held')
 status,body=request('/wp-admin/admin-post.php',data);response=json.loads(body)
 check(status==200 and response['success'] and '人工批准公开' in response['data']['message'],'explicit approval with a blank note succeeds through the actual administrator endpoint')
 check('data-row-id="'+str(f['task'])+'"' not in response['data']['html'] and 'view=resolved' in response['data']['html'],'approval response immediately removes the handled row from the issues table and offers resolved history')
 after=php('inspect',f['comment'],f['task'])
 check(after['status']=='1' and after['name']==before['name'] and after['body']==before['body'],'manual approval publishes only the chosen comment and preserves its name and body')
 check(after['result']['risk']=='high' and after['result']['manual']['action']=='approve' and bool(after['result']['manual']['reason']),'manual approval keeps the original machine risk and records the human decision')
 check('复核原因（选填）' in dialog,'secondary per-item review labels its reason as optional')
 secondary=next(x for x in p.forms if x['fields'].get('task_id')==str(f['task']) and any(i.get('id','').startswith('jyc-item-reason-') for i in x['inputs']))
 check('required' not in next(i for i in secondary['inputs'] if i['name']=='reason'),'secondary per-item reason has no browser required constraint')
 status,body=request('/wp-admin/admin-post.php',secondary['fields']|{'_jyc_async':'1','intent':'acknowledge','reason':''})
 check(status==200 and json.loads(body)['success'] and php('inspect',f['comment'],f['task'])['result']['manual']['action']=='acknowledge','per-item acknowledge accepts an empty reason through the real endpoint')
 bulk=next(x for x in p.forms if x['fields'].get('operation')=='dispose')
 check('required' not in next(i for i in bulk['inputs'] if i['name']=='reason'),'bulk moderation reason has no browser required constraint')
 before_oversized=php('inspect',f['comment'],f['task'])
 oversized=list(bulk['fields'].items())+[('_jyc_async','1'),('decision','hide')]+[('task_ids[]',str(1000000000+i)) for i in range(51)]
 status,body=request('/wp-admin/admin-post.php',oversized);rejected=json.loads(body)
 check(status==400 and not rejected['success'] and '最多处理 50 条' in rejected['data']['message'] and php('inspect',f['comment'],f['task'])==before_oversized,'oversized bulk requests are rejected before any content changes instead of being silently truncated')
 status,body=request('/wp-admin/admin-post.php',bulk['fields']|{'_jyc_async':'1','decision':'hide','reason':'','task_ids[]':str(f['task'])})
 check(status==200 and json.loads(body)['success'] and php('inspect',f['comment'],f['task'])['status']=='0','bulk hide accepts an empty reason and performs the requested action')
 status,body=request('/wp-admin/admin-post.php',secondary['fields']|{'_jyc_async':'1','intent':'restore','reason':''})
 restored=php('inspect',f['comment'],f['task'])
 check(status==200 and json.loads(body)['success'] and restored['status']=='1' and restored['result']['manual']['action']=='restore','per-item restore accepts an empty reason while retaining restoration evidence')
 print(json.dumps({'passed':len(checks),'tests':checks},ensure_ascii=False,indent=2))
finally:php('cleanup',f['post'])
