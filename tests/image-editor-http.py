import urllib.request,urllib.parse,urllib.error,http.cookiejar,pathlib,json,re,struct,sys
base='http://localhost:18082';checks=[]
if len(sys.argv)!=2:raise SystemExit('Usage: image-editor-http.py <local synthetic attachment ID>')
aid=int(sys.argv[1])
def check(value,label):
 if not value:raise AssertionError(label)
 checks.append(label)
def req(client,url,data=None):
 request=urllib.request.Request(url if url.startswith('http') else base+url,data=None if data is None else urllib.parse.urlencode(data).encode())
 try:r=client.open(request,timeout=30)
 except urllib.error.HTTPError as e:r=e
 return r.status,r.read(),r.headers
client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()));guest=urllib.request.build_opener()
req(client,'/wp-login.php');password=(pathlib.Path(__file__).parent/'admin-password').read_text().strip();status,body,_=req(client,'/wp-login.php',{'log':'compliance_admin','pwd':password,'testcookie':'1','redirect_to':base+'/wp-admin/'})
check(status==200 and b'wpadminbar' in body,'local administrator may access image tools')
status,body,_=req(client,'/wp-admin/admin.php?page=jyc-image-editor&attachment_id='+str(aid));match=re.search(rb'var jycImages\s*=\s*(\{.*?\});',body)
check(bool(match),'native image page includes its own scoped configuration')
config=json.loads(match[1]);nonce=config['nonce']
status,body,_=req(client,'/wp-admin/admin-ajax.php',{'action':'jyc_image_load','nonce':'bad','id':aid})
check(status==403 and not json.loads(body)['success'],'invalid authenticated image nonce is rejected')
status,body,_=req(client,'/wp-admin/admin-ajax.php',{'action':'jyc_image_load','nonce':nonce,'id':aid});result=json.loads(body)
check(status==200 and result['success'],'authorized image metadata loads')
d=result['data'];check(d['width']==960 and d['height']==500 and len(d['revision'])==64,'image editor receives source dimensions and a content revision')
def size(body):
 if body[:8]==b'\x89PNG\r\n\x1a\n':return struct.unpack('>II',body[16:24])
 i=2
 while i<len(body):
  marker,length=body[i+1],struct.unpack('>H',body[i+2:i+4])[0]
  if marker in(0xC0,0xC1,0xC2):h,w=struct.unpack('>HH',body[i+5:i+9]);return w,h
  i+=2+length
status,body,h=req(client,d['preview']);check(status==200 and h.get_content_type()=='image/jpeg' and size(body)==(960,500),'protected preview of an opaque image is a JPEG with the exact original aspect ratio')
check('private' in h.get('Cache-Control','') and 'no-store' not in h.get('Cache-Control',''),'the revision-named preview may be kept by the browser')
status,again,_=req(client,d['preview']);check(status==200 and again==body,'repeated previews are served from the same cached copy')
preview_nonce=urllib.parse.parse_qs(urllib.parse.urlparse(d['preview']).query)['nonce'][0]
status,_,_=req(client,'/wp-admin/admin-ajax.php',{'action':'jyc_image_save','nonce':preview_nonce,'id':aid,'revision':d['revision'],'boxes':'[]'});check(status==403,'the nonce in a preview URL cannot authorize saving the image')
status,_,_=req(client,d['preview'].replace('id='+str(aid),'id='+str(aid+1)));check(status==403,'a preview nonce is bound to its own image')
original_preview=body
boxes=json.dumps([{'x':.08,'y':.4,'w':.8,'h':.38,'mode':'gaussian'}])
status,blur,h=req(client,'/wp-admin/admin-ajax.php',{'action':'jyc_image_preview','nonce':nonce,'id':aid,'revision':d['revision'],'boxes':boxes})
check(status==200 and h.get_content_type()=='image/png' and blur!=original_preview and struct.unpack('>II',blur[16:24])==(960,500),'authorized Gaussian preview changes selected pixels while preserving image dimensions')
status,unchanged,_=req(client,d['preview']);check(status==200 and unchanged==original_preview,'Gaussian preview does not alter the original file')
status,_,_=req(guest,'/wp-admin/admin-ajax.php',{'action':'jyc_image_preview','nonce':nonce,'id':aid,'revision':d['revision'],'boxes':boxes});check(status==403,'Gaussian previews remain inaccessible to unauthenticated visitors')
status,_,_=req(client,'/wp-admin/admin-ajax.php',{'action':'jyc_image_preview','nonce':nonce,'id':aid,'revision':'0'*64,'boxes':boxes});check(status==409,'Gaussian preview rejects a stale source revision')
status,body,_=req(guest,d['preview']);check(status==403 and not json.loads(body)['success'],'preview URLs do not expose source pixels to guests')
status,body,_=req(guest,'/wp-admin/admin-ajax.php',{'action':'jyc_image_save','nonce':nonce,'id':aid,'boxes':'[]','reason':'guest'});check(status==400 or status==403,'unauthenticated image saves are rejected')
status,body,_=req(client,'/wp-admin/admin-ajax.php',{'action':'jyc_image_save','nonce':nonce,'id':aid,'revision':d['revision'],'boxes':'[]','reason':'invalid selection'});result=json.loads(body)
check(status==400 and not result['success'] and '框选' in result['data']['message'],'empty valid-session saves return a precise visible error')
print(json.dumps({'passed':len(checks),'tests':checks},ensure_ascii=False,indent=2))
