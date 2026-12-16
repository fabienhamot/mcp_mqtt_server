# Génère les icônes PNG (stdlib uniquement). Usage : python3 make_icons.py <dossier icons>
import sys, zlib, struct, os
def png(path, size, pad):
    bg=(15,23,42); on=(56,189,248); off=(30,41,59)
    s=size-2*pad; cell=s/8; r=cell*0.38
    rows=[]
    for py in range(size):
        row=bytearray([0])
        for px in range(size):
            c=bg
            gx=(px-pad)/cell; gy=(py-pad)/cell
            if 0<=gx<8 and 0<=gy<8:
                x,y=int(gx),int(gy)
                cx,cy=pad+cell*(x+.5),pad+cell*(y+.5)
                if (px+.5-cx)**2+(py+.5-cy)**2<=r*r:
                    c=on if ((x+y)%3==0 or y in (3,4)) else off
            row+=bytes(c)
        rows.append(bytes(row))
    raw=b''.join(rows)
    def chunk(t,d): return struct.pack('>I',len(d))+t+d+struct.pack('>I',zlib.crc32(t+d)&0xffffffff)
    data=b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',size,size,8,2,0,0,0))+chunk(b'IDAT',zlib.compress(raw,9))+chunk(b'IEND',b'')
    open(path,'wb').write(data)
d=sys.argv[1]; os.makedirs(d,exist_ok=True)
png(f'{d}/icon-192.png',192,20); png(f'{d}/icon-512.png',512,52)
png(f'{d}/icon-maskable-512.png',512,110); png(f'{d}/apple-touch-icon.png',180,18)
