exec((__import__('pathlib').Path(__file__).parent/'admin-feedback-http.py').read_text().split("request('/wp-login.php');password=")[0])
import time

def fixture(mode):
 r=subprocess.run(['docker','compose','exec','-T','wordpress','php','/tests/async-url-fixture.php',mode],cwd=DEV,capture_output=True,text=True,check=True)
 return json.loads(r.stdout)
fixture('backup')
try:
 request('/wp-login.php');request('/wp-login.php',{'log':'compliance_admin','pwd':(pathlib.Path(__file__).parent/'admin-password').read_text().strip(),'redirect_to':BASE+'/wp-admin/','testcookie':'1'})
 f=form('settings','settings');before=fixture('state')
 status,r,h=action(f,operation='refresh_url_reports',_wpnonce='invalid')
 check(status==403 and not r['success'] and fixture('state')['settings_digest']==before['settings_digest'],'invalid verification cannot queue or save settings')
 status,r,h=action(f,operation='refresh_url_reports');after=fixture('state')
 check(status==200 and r['success'] and '报告更新已提交后台' in r['data']['message'],'actual settings endpoint immediately returns queued progress')
 check(after['scheduled'] and after['status']['pending']>0,'persistent background work exists after the HTTP request finishes')
 check(after['report_digest']==before['report_digest'],'save request did not process or rewrite any report')
 check(after['vault_digest']==before['vault_digest'],'blank key inputs preserve encrypted service credentials')
 html=r['data']['html'];footer=html.split('class="jyc-settings-actions"',1)[1]
 check('保存设置' in footer and '保存并更新已有报告' in footer and 'data-jyc-settings-feedback' in footer,'both footer actions and their local feedback are returned together')
 nonce=r['data']['nonce'];poll={'action':'jyc_admin_snapshot','tab':'settings','_wpnonce':nonce}
 status,body,_,_=request('/wp-admin/admin-ajax.php',poll);snap=json.loads(body)['data']
 check(status==200 and snap['url_rules']['pending']>0 and 'html' not in snap,'progress endpoint returns only status and cannot replace an edited settings form')
 check(fixture('state')['report_digest']==after['report_digest'],'reading progress does not execute report updates')
 fixture('process');state=fixture('state')
 check(state['status']['pending']==0 and state['report_digest']!=after['report_digest'],'background action completes reports independently of browser polling')
 status,body,_,_=request('/wp-admin/admin-ajax.php',poll);snap=json.loads(body)['data']
 check(snap['url_rules']['pending']==0 and '更新全部' in snap['message'],'subsequent polling displays completion without navigation')
 print(json.dumps({'passed':len(checks),'tests':checks},ensure_ascii=False,indent=2))
finally:fixture('restore')
