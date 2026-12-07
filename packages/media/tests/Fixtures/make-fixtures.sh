#!/bin/sh
set -eu
apk add -q --no-cache py3-pillow exiftool >/dev/null
cd /out
python3 - <<'PY'
from PIL import Image, ImageDraw, ImageCms
import io
img = Image.new('RGB', (64, 48), (200, 80, 40))
d = ImageDraw.Draw(img); d.rectangle([0,0,20,47], fill=(30,90,200))   # left band shows orientation
icc = ImageCms.ImageCmsProfile(ImageCms.createProfile('sRGB')).tobytes()
img.save('photo.jpg', quality=85, icc_profile=icc)
img.save('photo-progressive.jpg', quality=85, progressive=True)
img.save('photo.png', icc_profile=icc)
img.save('photo.webp', quality=80, icc_profile=icc)
frames = [Image.new('P', (16, 16), i) for i in (1, 2)]
frames[0].save('anim.gif', save_all=True, append_images=frames[1:], loop=0, duration=100, comment=b'secret comment')
PY
# A thumbnail to embed as IFD1: the uncropped original
python3 -c "from PIL import Image; Image.new('RGB',(16,12),(255,0,0)).save('thumb.jpg')"
for f in photo.jpg photo-progressive.jpg; do
  exiftool -q -overwrite_original \
    -Make=Acme -Model='Phone 9' -SerialNumber=SN123456789 -BodySerialNumber=SN123456789 \
    -DateTimeOriginal='2026:05:01 10:00:00' -CreateDate='2026:05:01 10:00:00' \
    -GPSLatitude=41.1171 -GPSLatitudeRef=N -GPSLongitude=20.8016 -GPSLongitudeRef=E \
    -Orientation#=6 -Artist='Ada Lovelace' -Copyright='Ada' \
    '-ThumbnailImage<=thumb.jpg' \
    -XMP:Creator='Ada Lovelace' -XMP:City=Ohrid -IPTC:By-line='Ada Lovelace' -IPTC:City=Ohrid \
    -Comment='secret comment' "$f"
done
exiftool -q -overwrite_original -Orientation#=6 -GPSLatitude=41.1171 -GPSLatitudeRef=N -Artist='Ada Lovelace' -XMP:Creator='Ada Lovelace' -PNG:Comment='secret comment' -ModifyDate='2026:05:01 10:00:00' photo.png
exiftool -q -overwrite_original -Orientation#=6 -GPSLatitude=41.1171 -GPSLatitudeRef=N -Artist='Ada Lovelace' -XMP:Creator='Ada Lovelace' photo.webp
exiftool -q -overwrite_original -XMP:Creator='Ada Lovelace' anim.gif
rm thumb.jpg
printf '%%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%%%EOF\n' > doc.pdf
printf '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' > script.svg
printf '<!doctype html><script>alert(1)</script>' > page.html
ls -la; exiftool -s -G1 -Orientation -GPSLatitude -SerialNumber -Artist -Creator -Comment -ThumbnailImage photo.jpg photo.png photo.webp anim.gif 2>/dev/null | head -40
chown -R "$OWNER" /out
