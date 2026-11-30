/**
 * Logs out on the device as soon as the Owner's idle timeout passes, so a
 * shared tablet never stays open. The server enforces the same rule on its side.
 */
const EVENTS = ['pointerdown', 'keydown', 'touchstart', 'wheel'];

export function startIdleWatch(auth, router) {
    let last = Date.now();
    const touch = () => { last = Date.now(); };
    EVENTS.forEach((e) => window.addEventListener(e, touch, { passive: true }));

    setInterval(async () => {
        if (!auth.isAuthenticated) return;
        const limit = (auth.settings.idle_timeout_minutes || 15) * 60 * 1000;
        if (Date.now() - last > limit) {
            await auth.logout('idle');
            router.replace({ name: 'login' });
        }
    }, 15_000);
}
