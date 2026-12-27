# Sanad | سَنَد
# --------------------------------------------------------------
# File        : tls_front.py
# Description : أداة مساعدة: tls_front
# Version     : 2.0.0
# Author      : خضر الحليفي — https://alrase.site
# Copyright   : © alrase.site — جميع الحقوق محفوظة
# ==============================================================
# واجهة TLS أمام نظام الطلبات (للاختبار فقط)
import http.server, ssl, sys, urllib.request, urllib.error
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers['Content-Length']))
        req = urllib.request.Request('http://127.0.0.1:8993/', body, {'Content-Type': 'application/json', 'X-Signature': self.headers.get('X-Signature', '')})
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        try:
            r = opener.open(req, timeout=10); code, data = r.status, r.read()
        except urllib.error.HTTPError as e:
            code, data = e.code, e.read()
        self.send_response(code); self.send_header('Content-Length', str(len(data))); self.end_headers(); self.wfile.write(data)
s = http.server.ThreadingHTTPServer((sys.argv[1], 8443), H)
c = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); c.load_cert_chain(sys.argv[2], sys.argv[3])
s.socket = c.wrap_socket(s.socket, server_side=True); s.serve_forever()
