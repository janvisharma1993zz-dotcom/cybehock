==================================================
BILL UPDATE - Required Libraries
==================================================
Package: com.leo.bill1
==================================================

This app requires OkHttp and OkIO for WebSocket support.

DOWNLOAD JARS:
--------------
1. OkHttp 3.12.x (or 4.x for Android 5+):
   https://repo1.maven.org/maven2/com/squareup/okhttp3/okhttp/3.12.13/okhttp-3.12.13.jar

2. OkIO 1.17.x:
   https://repo1.maven.org/maven2/com/squareup/okio/okio/1.17.6/okio-1.17.6.jar

Place BOTH .jar files in this directory (libs/):
  libs/
    okhttp-3.12.13.jar
    okio-1.17.6.jar

AIDE should automatically pick up JARs from the libs/ folder.

IMPORTANT NOTES:
----------------
- These are NOT AndroidX libraries — they are third-party networking libs
- The app uses ZERO AndroidX dependencies (no AppCompat, no WorkManager, etc.)
- Pure Android framework + OkHttp only

VERIFY YOUR BUILD:
------------------
In AIDE:
1. Open the project
2. Ensure all .jar files are in libs/
3. Build -> Compile
4. If you get "package okhttp3 does not exist" error,
   the JARs were not picked up — try adding them via
   AIDE's "Add Library" option or check project.properties
