#!/usr/bin/env python3
"""Verify the real administrator settings POST without printing any credentials."""
import hashlib,http.cookiejar,json,pathlib,subprocess,urllib.request,urllib.error,urllib.parse
from html.parser import HTMLParser
BASE='http://localhost:18082'
ROOT=pathlib.Path(__file__).resolve().parents[1]
DEV=ROOT/'dev'
# The reproducible development bundle places compose.yaml alongside tests/.
if not (DEV/'compose.yaml').exists(): DEV=pathlib.Path(__file__).resolve().parents[1]
class Forms(HTMLParser):
    def __init__(self):super().__init__(convert_charrefs=True);self.forms=[];self.form=None;self.select=None;self.option=None;self.area=None
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag=='form':self.form={};return
        if self.form is None:return
        if tag=='input' and a.get('name'):
            if a.get('type') in ['checkbox','radio'] and 'checked' not in a:return
            self.form[a['name']]=a.get('value','on' if a.get('type')=='checkbox' else '')
        elif tag=='select':self.select=a.get('name');self.option=None
        elif tag=='option' and self.select:
            if self.select not in self.form or 'selected' in a:self.form[self.select]=a.get('value','')
        elif tag=='textarea':self.area=a.get('name');self.form[self.area]=''
    def handle_data(self,data):
        if self.form is not None and self.area:self.form[self.area]+=data
    def handle_endtag(self,tag):
        if tag=='form' and self.form is not None:self.forms.append(self.form);self.form=None
        elif tag=='select':self.select=None
        elif tag=='textarea':self.area=None

def digest():
    code='require "wp-load.php"; echo hash("sha256",serialize(get_option(Compliance\\Vault::OPTION)));'
    return subprocess.run(['docker','compose','exec','-T','wordpress','php','-r',code],cwd=DEV,capture_output=True,text=True,check=True).stdout.strip()
jar=http.cookiejar.CookieJar();opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar));results=[]
def get(path):return opener.open(BASE+path,timeout=30).read().decode()
def post(path,data):
    req=urllib.request.Request(BASE+path,data=urllib.parse.urlencode(data).encode(),headers={'Referer':BASE+'/wp-admin/admin.php?page=compliance&tab=settings'})
    try:r=opener.open(req,timeout=30)
    except urllib.error.HTTPError as e:r=e
    return r.status,r.read().decode(),r.geturl()
def check(value,label):
    if not value:raise AssertionError(label)
    results.append(label)
get('/wp-login.php')
password=(pathlib.Path(__file__).resolve().parent/'admin-password').read_text().strip()
status,_,url=post('/wp-login.php',{'log':'compliance_admin','pwd':password,'wp-submit':'Log In','redirect_to':BASE+'/wp-admin/','testcookie':'1'})
check(status==200 and '/wp-admin/' in url,'existing administrator can access backend')
html=get('/wp-admin/admin.php?page=compliance&tab=settings');parser=Forms();parser.feed(html)
form=next(f for f in parser.forms if f.get('operation')=='settings')
check('cdn_enabled' not in form and 'cdn_domains' not in form and '网站缓存刷新' not in html,'CDN refresh controls are absent from the real settings page')
fields=['aliyun_access_key_id','aliyun_access_key_secret','aliyun_security_token','phone_encryption_key']
check(all(form.get(k)=='' for k in fields),'all credential fields are empty in the real administrator form')
before=digest();bad=form.copy();bad['_wpnonce']='invalid';bad['aliyun_access_key_secret']='must-not-save-http-fixture'
status,_,_=post('/wp-admin/admin-post.php',bad)
check(status==403 and digest()==before,'invalid nonce cannot update stored credentials')
status,html,url=post('/wp-admin/admin-post.php',form)
check(status==200 and 'tab=settings' in url,'saving returns to the settings tab')
check('设置已保存' in html and digest()==before,'real blank form save preserves encrypted credential values')
parser=Forms();parser.feed(html);saved=next(f for f in parser.forms if f.get('operation')=='settings')
check(all(saved.get(k)=='' for k in fields),'saved credentials are not echoed after redirect')
check('wp-config.php' not in html,'real settings flow requires no configuration-file edit')
def php(code,*args):
    return subprocess.run(['docker','compose','exec','-T','wordpress','php','-r',code,*args],cwd=DEV,capture_output=True,text=True,check=True).stdout.strip()
snapshot=php('require "wp-load.php"; echo base64_encode(serialize(get_option("jyc_settings")));')
try:
    partial=saved.copy();partial['sms_daily_limit']='0';partial['keywords']='HTTP 分项保存验证'
    status,html,url=post('/wp-admin/admin-post.php',partial)
    check(status==200 and 'tab=settings' in url,'partial validation failures return to the correct settings tab')
    check('有效配置已保存' in html,'real HTTP response confirms partial save instead of rejecting the entire form')
    parser=Forms();parser.feed(html);after=next(f for f in parser.forms if f.get('operation')=='settings')
    check(after['keywords']=='HTTP 分项保存验证','valid keyword update persists despite an invalid limit')
    check(after['sms_daily_limit']==saved['sms_daily_limit'],'invalid limit preserves the original persisted value')
    check('jyc-error-sms_daily_limit' in html and 'aria-invalid="true"' in html,'real response associates the error with its input')
    check(digest()==before and all(after.get(k)=='' for k in fields),'partial ordinary-field save keeps credential ciphertext and blank display unchanged')
finally:
    php('require "wp-load.php"; update_option("jyc_settings",unserialize(base64_decode($argv[1])),false); delete_transient("jyc_settings_feedback_1");',snapshot)
print(json.dumps({'passed':len(results),'tests':results},ensure_ascii=False,indent=2))
