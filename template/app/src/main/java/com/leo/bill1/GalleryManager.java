package com.leo.bill1;

import android.content.ContentResolver;
import android.content.ContentUris;
import android.content.Context;
import android.database.Cursor;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.net.Uri;
import android.os.Build;
import android.provider.MediaStore;
import android.util.Base64;
import android.util.Log;
import android.util.Size;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;

/**
 * GalleryManager.java
 *
 * Handles gallery operations:
 *   1. listPage()    — returns metadata + base64 thumbnail for a page of images
 *   2. getFilePath() — resolves a media ID to an absolute file path
 *
 * Thumbnails: 200x200 px, JPEG quality 60.
 * ZERO AndroidX dependencies.
 */
public class GalleryManager {

    private static final String TAG = "GalleryManager";

    private static final int THUMB_SIZE = 200;
    private static final int THUMB_QUAL = 60;
    public static final int PAGE_SIZE = 30;

    private static final String[] PROJECTION = {
            MediaStore.Images.Media._ID,
            MediaStore.Images.Media.DISPLAY_NAME,
            MediaStore.Images.Media.SIZE,
            MediaStore.Images.Media.DATE_TAKEN,
            MediaStore.Images.Media.DATE_MODIFIED,
            MediaStore.Images.Media.MIME_TYPE,
            MediaStore.Images.Media.WIDTH,
            MediaStore.Images.Media.HEIGHT,
            MediaStore.Images.Media.BUCKET_DISPLAY_NAME,
            MediaStore.Images.Media.DATA
    };

    // ─── Public API ──────────────────────────────────────────────────────────

    /**
     * Returns a JSON object with metadata + thumbnails for one page.
     */
    public static JSONObject listPage(Context context, int page) {
        JSONObject result = new JSONObject();
        JSONArray items = new JSONArray();

        ContentResolver cr = context.getContentResolver();
        Uri mediaUri = MediaStore.Images.Media.EXTERNAL_CONTENT_URI;
        int offset = page * PAGE_SIZE;

        Cursor cursor = null;
        int total = 0;

        try {
            String sortOrder = MediaStore.Images.Media.DATE_TAKEN + " DESC";
            cursor = cr.query(mediaUri, PROJECTION, null, null, sortOrder);

            if (cursor != null) {
                total = cursor.getCount();
                int startPos = offset;
                int endPos = Math.min(offset + PAGE_SIZE, total);

                if (startPos < total) {
                    cursor.moveToPosition(startPos);

                    for (int i = startPos; i < endPos; i++) {
                        if (!cursor.moveToPosition(i)) break;
                        try {
                            JSONObject item = buildItem(context, cr, cursor);
                            if (item != null) items.put(item);
                        } catch (Exception e) {
                            Log.w(TAG, "Item skip at position " + i + ": " + e.getMessage());
                        }
                    }
                }
            }

            result.put("total", total);
            result.put("page", page);
            result.put("page_size", PAGE_SIZE);
            result.put("items", items);

        } catch (Exception e) {
            Log.e(TAG, "listPage error: " + e.getMessage());
            try {
                result.put("total", 0);
                result.put("page", page);
                result.put("page_size", PAGE_SIZE);
                result.put("items", items);
                result.put("error", e.getMessage());
            } catch (Exception ignored) {}
        } finally {
            if (cursor != null) {
                try { cursor.close(); } catch (Exception ignored) {}
            }
        }

        return result;
    }

    /**
     * Returns the absolute file path for a given MediaStore image ID.
     */
    public static String getFilePath(Context context, long mediaId) {
        String[] projection = {MediaStore.Images.Media.DATA};
        String selection = MediaStore.Images.Media._ID + " = ?";
        String[] args = {String.valueOf(mediaId)};

        Cursor cursor = null;
        try {
            cursor = context.getContentResolver().query(
                    MediaStore.Images.Media.EXTERNAL_CONTENT_URI,
                    projection, selection, args, null);
            if (cursor != null && cursor.moveToFirst()) {
                return cursor.getString(0);
            }
        } catch (Exception e) {
            Log.e(TAG, "getFilePath error: " + e.getMessage());
        } finally {
            if (cursor != null) {
                try { cursor.close(); } catch (Exception ignored) {}
            }
        }
        return null;
    }

    // ─── Private helpers ─────────────────────────────────────────────────────

    private static JSONObject buildItem(Context context, ContentResolver cr, Cursor cursor) throws Exception {
        long id = cursor.getLong(cursor.getColumnIndexOrThrow(MediaStore.Images.Media._ID));
        String name = safeStr(cursor, MediaStore.Images.Media.DISPLAY_NAME);
        long size = cursor.getLong(cursor.getColumnIndexOrThrow(MediaStore.Images.Media.SIZE));
        long dateTaken = cursor.getLong(cursor.getColumnIndexOrThrow(MediaStore.Images.Media.DATE_TAKEN));
        long dateMod = cursor.getLong(cursor.getColumnIndexOrThrow(MediaStore.Images.Media.DATE_MODIFIED));
        String mime = safeStr(cursor, MediaStore.Images.Media.MIME_TYPE);
        int width = cursor.getInt(cursor.getColumnIndexOrThrow(MediaStore.Images.Media.WIDTH));
        int height = cursor.getInt(cursor.getColumnIndexOrThrow(MediaStore.Images.Media.HEIGHT));
        String album = safeStr(cursor, MediaStore.Images.Media.BUCKET_DISPLAY_NAME);
        String path = safeStr(cursor, MediaStore.Images.Media.DATA);

        String thumbB64 = generateThumbnail(context, cr, id, path);

        JSONObject item = new JSONObject();
        item.put("id", id);
        item.put("name", name != null ? name : "");
        item.put("size", size);
        item.put("date_taken", dateTaken);
        item.put("date_mod", dateMod);
        item.put("mime", mime != null ? mime : "image/jpeg");
        item.put("width", width);
        item.put("height", height);
        item.put("album", album != null ? album : "");
        item.put("path", path != null ? path : "");
        item.put("thumb", thumbB64 != null ? thumbB64 : "");
        return item;
    }

    private static String safeStr(Cursor c, String col) {
        try {
            return c.getString(c.getColumnIndexOrThrow(col));
        } catch (Exception e) {
            return null;
        }
    }

    /**
     * Tries three strategies:
     *   1. loadThumbnail() — Android 10+, best quality
     *   2. MediaStore Thumbnails legacy API
     *   3. Manual BitmapFactory decode with inSampleSize
     */
    private static String generateThumbnail(Context context, ContentResolver cr, long id, String path) {
        Bitmap bmp = null;

        // Strategy 1: ContentResolver.loadThumbnail (API 29+)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            try {
                bmp = cr.loadThumbnail(
                        ContentUris.withAppendedId(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, id),
                        new Size(THUMB_SIZE, THUMB_SIZE),
                        null
                );
            } catch (Exception ignored) {}
        }

        // Strategy 2: Legacy MediaStore thumbnails
        if (bmp == null) {
            try {
                bmp = MediaStore.Images.Thumbnails.getThumbnail(
                        cr, id, MediaStore.Images.Thumbnails.MINI_KIND, null);
            } catch (Exception ignored) {}
        }

        // Strategy 3: Manual decode from file path
        if (bmp == null && path != null) {
            try {
                BitmapFactory.Options opts = new BitmapFactory.Options();
                opts.inJustDecodeBounds = true;
                BitmapFactory.decodeFile(path, opts);
                int scale = 1;
                while (opts.outWidth / scale > THUMB_SIZE || opts.outHeight / scale > THUMB_SIZE) {
                    scale *= 2;
                }
                opts.inJustDecodeBounds = false;
                opts.inSampleSize = scale;
                bmp = BitmapFactory.decodeFile(path, opts);
            } catch (Exception ignored) {}
        }

        if (bmp == null) return null;

        try {
            int w = bmp.getWidth();
            int h = bmp.getHeight();
            if (w > 0 && h > 0) {
                float ratio = Math.min((float) THUMB_SIZE / w, (float) THUMB_SIZE / h);
                bmp = Bitmap.createScaledBitmap(bmp, (int) (w * ratio), (int) (h * ratio), true);
            }
            ByteArrayOutputStream baos = new ByteArrayOutputStream();
            bmp.compress(Bitmap.CompressFormat.JPEG, THUMB_QUAL, baos);
            bmp.recycle();
            return Base64.encodeToString(baos.toByteArray(), Base64.NO_WRAP);
        } catch (Exception e) {
            return null;
        }
    }
}
