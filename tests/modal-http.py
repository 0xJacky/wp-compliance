#!/usr/bin/env python3
import http.cookiejar,json,secrets,urllib.request,urllib.error,urllib.parse,re,sys,pathlib,subprocess
# Every run creates new accounts; reset this disposable site's rate-limit counters first.
subprocess.run(['docker','compose','exec','-T','wordpress','php','-r','require "/var/www/html/wp-load.php"; if (wp_get_environment_type() !== "local") { exit(2); } global $wpdb; $wpdb->query("DELETE FROM " . Compliance\\Store::table("limits"));'],cwd=pathlib.Path(__file__).resolve().parents[1]/'dev',check=True,capture_output=True)
BASE='http://localhost:18082';ARTICLE='/?p='+str(int(sys.argv[1]) if len(sys.argv)>1 else 92);TARGET=BASE+ARTICLE+'#respond';results=[]
jar=http.cookiejar.CookieJar();opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
def call(path,body=None,headers=None):
    request=urllib.request.Request(BASE+path,data=json.dumps(body).encode() if body is not None else None,headers=headers or {})
    try:r=opener.open(request,timeout=35)
    except urllib.error.HTTPError as e:r=e
    raw=r.read().decode();
    try:data=json.loads(raw)
    except json.JSONDecodeError:data=raw
    return r.status,data,r.headers

def check(ok,name):
    if not ok:raise AssertionError(name)
    results.append(name)
code,article,_=call(ARTICLE)
check(code==200 and 'data-jyc-phone-open' in article and '<dialog id="jyc-phone-dialog"' in article,'guest article contains a modal trigger and a closed native dialog')
check('jyc_phone=1' in article and 'redirect_to=' in article,'article trigger provides an existing-route fallback')
code,fallback,_=call('/wp-login.php?'+urllib.parse.urlencode({'jyc_phone':'1','redirect_to':TARGET}))
check(code==200 and 'jyc-phone-fallback' in fallback and 'data-jyc-phone-form' in fallback,'native login fallback works without creating a WordPress Page')
code,bad,_=call('/wp-admin/admin-ajax.php?action=jyc_phone_session',headers={'Origin':'https://attacker.example'})
check(code==403 and bad['success'] is False,'cross-origin bootstrap requests cannot receive authentication state')
code,boot,hdr=call('/wp-admin/admin-ajax.php?action=jyc_phone_session',headers={'Origin':BASE})
check(code==200 and boot['success'] and not boot['data']['logged_in'] and boot['data']['nonce']=='','uncached bootstrap initializes the guest without an account nonce')
check('no-store' in hdr.get('Cache-Control',''),'bootstrap state cannot be shared through page caches')
csrf=boot['data']['csrf'];headers={'Origin':BASE,'Content-Type':'application/json','X-JYC-CSRF':csrf}
phone='199'+str(secrets.randbelow(100000000)).zfill(8)
code,sent,_=call('/?rest_route=/compliance/v1/phone/send',{'phone':phone,'consent':True},headers)
check(code==200,'modal-style guest SMS request passes origin and CSRF checks')
code,wrong,_=call('/?rest_route=/compliance/v1/phone/verify',{'challenge':sent['challenge'],'code':'000000'},headers)
check(code==400,'wrong OTP remains rejected')
code,verified,_=call('/?rest_route=/compliance/v1/phone/verify',{'challenge':sent['challenge'],'code':'654321','redirect_to':TARGET},headers)
check(code==200 and verified['redirect']==TARGET,'successful proof logs in and preserves the original article comment target')
code,auth,hdr=call('/wp-admin/admin-ajax.php?action=jyc_phone_session',headers={'Origin':BASE})
check(code==200 and auth['data']['logged_in'] and auth['data']['verified'] and bool(auth['data']['nonce']),'fresh bootstrap recognizes the new login cookie and returns a current account nonce')
code,rest,_=call('/?rest_route=/compliance/v1/phone/session',headers={'X-WP-Nonce':auth['data']['nonce']})
check(code==200 and rest['logged_in'] and rest['verified'],'fresh nonce authenticates REST requests without depending on cached article HTML')
code,article,_=call(ARTICLE);check(code==200 and 'id="comment"' in article,'verified account returns to an editable article comment form')
code,html,_=call('/wp-admin/admin.php?page=compliance')
check(code==403,'modal-created subscriber cannot access administrator configuration')
print(json.dumps({'passed':len(results),'tests':results},ensure_ascii=False,indent=2))
