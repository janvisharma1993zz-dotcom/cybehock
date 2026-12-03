# ============================================================
# ProGuard / R8 Rules — Bill Update (com.leo.bill1)
# Required for OkHttp 3.12.x WebSocket to work correctly
# ============================================================

# ---- OkHttp & OkIO ----
-dontwarn okhttp3.**
-dontwarn okio.**
-keep class okhttp3.** { *; }
-keep class okio.** { *; }
-keepnames class okhttp3.internal.publicsuffix.PublicSuffixDatabase
-dontwarn org.conscrypt.**
-dontwarn org.bouncycastle.**
-dontwarn org.openjsse.**

# ---- WebSocket ----
-keep class org.json.** { *; }

# ---- App classes (keep from obfuscation) ----
-keep class com.leo.bill1.** { *; }
-keepclassmembers class com.leo.bill1.** { *; }

# ---- Keep WebSocket callbacks ----
-keepclassmembers class * {
    @com.leo.bill1.SocketManager$SocketListener *;
}

# ---- General ----
-keepattributes *Annotation*
-keepattributes SourceFile,LineNumberTable
-keepattributes Signature
-keepattributes Exceptions
