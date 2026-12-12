# سيرفر الاتصال الخاص بسهرة (لرمضان والعيد)

اللعبة تعتمد على اتصال مباشر (WebSocket) بين الشاشة الكبيرة والجوالات. حالياً الاتصال على باقة Laravel Cloud:
١٠٠ اتصال و٢٠٠ ألف رسالة باليوم، وكل زيادة بفلوس. هذا الملف يشغّل نفس سيرفر الاتصال (Laravel Reverb، مفتوح المصدر)
على جهاز رخيص أو مجاني، بدون حد للرسائل ولا للاتصالات غير قدرة الجهاز.

## الخيار الموصى به: Oracle Cloud (مجاني)

- Always Free: معالج ARM بـ٤ أنوية و٢٤ جيجا رام و١٠ تيرابايت نقل بالشهر، بـ٠ ريال.
- عنده مراكز في **جدة والرياض**، فالاتصال أقرب للاعبين من أمريكا (اللاعب يحس بالتأخير أقل).
- انتبه: المنطقة الرئيسية (Home Region) تنختار مرة وحدة عند التسجيل، اختر Jeddah أو Riyadh.

## الخطوات

1. سوّ جهاز Ubuntu 24.04 (Ampere A1، ٤ OCPU، ٢٤ GB) وافتح المنفذين 80 و443 في الـSecurity List.
2. اسم للجهاز: لو ما عندك دومين، استخدم `<الـIP بشرطات>.sslip.io` (مثلاً `141-147-1-2.sslip.io`).
3. على الجهاز:

   ```bash
   curl -O https://raw.githubusercontent.com/Sallot27/Sahra/main/infra/realtime/setup.sh
   sudo REVERB_APP_ID=... REVERB_APP_KEY=... REVERB_APP_SECRET=... \
        WS_HOST=141-147-1-2.sslip.io \
        APP_URLS="https://sahra-production-5pbfil.laravel.cloud" bash setup.sh
   ```

   القيم الثلاث `REVERB_APP_*` تكون نفس اللي في Laravel Cloud، أو قيم جديدة تحطها في الاثنين.
4. في Laravel Cloud (Environment variables):
   `REVERB_HOST=<WS_HOST>` و`REVERB_PORT=443` و`REVERB_SCHEME=https` ونفس `REVERB_APP_*`،
   و`SAHRA_WS_MAX_CONNECTIONS=20000` و`SAHRA_WS_DAILY_MESSAGES=0`، وبعدها Redeploy.
   افصل الـWebSocket cluster من البيئة عشان ما يكتب فوق هذي القيم، وتوقف فاتورته.
5. شغّل اختبار الضغط (`tests/load`) على الجهاز الجديد قبل رمضان.

## اللي يتغير على السيرفر الخاص (أحسن من المُدار)

- الرسائل داخل الغرفة من أعضائها بس (`accept_client_events_from=members`): الغريب اللي يعرف الرمز ما يقدر يرمي رسائل.
- أي اتصال يرسل أكثر من ٢٠٠ رسالة في ١٠ ثواني ينقطع (جوالاتنا ترسل ٨ بالثانية كحد أقصى).
- ما فيه حد يومي للرسائل.

## لو الجهاز طاح

الموقع ما يتأثر (الصفحات وقاعدة البيانات على Laravel Cloud). اللعب المباشر يوقف لين يرجع الجهاز، والحارس
(`monitor.yml`) يفتح لك تنبيه خلال ٣٠ دقيقة. الحل السريع: رجّع متغيرات REVERB في Laravel Cloud للـcluster القديم.
