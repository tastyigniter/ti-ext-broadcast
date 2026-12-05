;(function () {
    "use strict"

    window.Broadcast = {
        event: undefined,

        init: function () {
            if (window.Echo === undefined) {
                console.error('Broadcast.Echo is undefined, configure the broadcast settings from the admin panel.');
                return;
            }

            Broadcast.registerSocketIdHeader()

            if (!app.broadcast.pusherUserChannel)
                return;

            document.querySelectorAll('[data-control="notification-list"]').forEach(function (container) {
                container.addEventListener('click', function (event) {
                    const toggle = event.target.closest('[data-bs-toggle="dropdown"]')
                    if (toggle && container.contains(toggle)) {
                        Broadcast.checkNotificationPermission()
                    }
                });
            });

            Broadcast.user().notification(Broadcast.pushNotification)
        },

        // Send the Echo socket ID with every ti.request call so ->toOthers() broadcasts
        // skip the current user (Echo only does this itself for axios, jQuery.ajax and Turbo).
        registerSocketIdHeader: function () {
            if (!window.ti || !window.ti.request || !Array.isArray(window.ti.request.headerProviders))
                return;

            window.ti.request.headerProviders.push(function () {
                const socketId = window.Echo.socketId()

                return socketId ? {'X-Socket-Id': socketId} : {}
            })
        },

        channel: function (name) {
            return window.Echo.channel(name)
        },

        user: function () {
            return window.Echo.private(app.broadcast.pusherUserChannel)
        },

        pushNotification: function (notification) {
            // Let's check if the browser supports notifications
            if (!('Notification' in window)) {
                console.error('This browser does not support notifications.');
                return;
            }

            // Let's check whether notification permissions have already been granted
            if (Notification.permission === 'granted') {
                Broadcast.createNotification(notification)
            } else if (Notification.permission !== 'denied') {
                Notification.requestPermission().then(permission => {
                    if (permission === 'granted') {
                        Broadcast.createNotification(notification)
                    }
                });
            }
        },

        checkNotificationPermission: function () {
            if (!('Notification' in window)) {
                console.error('This browser does not support notifications.');
                return;
            }

            Notification.requestPermission()
                .then(Broadcast.permissionGranted)
                .catch(Broadcast.permissionDenied);
        },

        permissionGranted: function (permission) {
        },

        permissionDenied: function (error) {
        },

        createNotification: function (notification) {
            const notificationObject = new Notification(notification.title, {
                body: notification.message,
            });

            notificationObject.onclick = function (event) {
                event.preventDefault(); // prevent the browser from focusing the Notification's tab
                window.focus();
                window.location = notification.url
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            Broadcast.init();
        });
    } else {
        Broadcast.init();
    }
})();
