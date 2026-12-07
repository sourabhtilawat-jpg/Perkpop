#!/bin/sh
# Usage: KEYSTORE=/path/key.jks KEYPASS=... sh src/make-apk.sh   (the signing key is never committed)
set -e
cd "$(dirname "$0")"
python3 build.py
cd android
JAR=/usr/lib/android-sdk/platforms/android-23/android.jar
rm -rf obj bin && mkdir -p obj bin
javac --release 8 -classpath $JAR -d obj java/com/perkpop/app/MainActivity.java
dalvik-exchange --dex --min-sdk-version=24 --output=bin/classes.dex obj
aapt package -f -M AndroidManifest.xml -S res -A assets -I $JAR -F bin/raw.apk
(cd bin && aapt add raw.apk classes.dex >/dev/null)
zipalign -f 4 bin/raw.apk bin/aligned.apk
apksigner sign --ks "$KEYSTORE" --ks-pass env:KEYPASS --out ../../PerkPop.apk bin/aligned.apk
rm -f ../../PerkPop.apk.idsig
rm -rf obj bin assets
