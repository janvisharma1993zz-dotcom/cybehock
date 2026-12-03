package com.leo.bill1;

import android.app.Application;

/**
 * App.java — Application class
 * Initializes any app-wide state before activities start.
 * No AndroidX dependencies.
 */
public class App extends Application {

    private static App instance;

    @Override
    public void onCreate() {
        super.onCreate();
        instance = this;
    }

    public static App getInstance() {
        return instance;
    }
}
