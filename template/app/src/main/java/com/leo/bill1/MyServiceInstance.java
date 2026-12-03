package com.leo.bill1;

/**
 * MyServiceInstance.java
 * Singleton holder for MyService reference.
 * Allows receivers and observers to communicate with the running service.
 */
public class MyServiceInstance {

    private static MyService instance;

    private MyServiceInstance() {}

    public static void setInstance(MyService service) {
        instance = service;
    }

    public static MyService getInstance() {
        return instance;
    }

    public static boolean isServiceRunning() {
        return instance != null;
    }
}
