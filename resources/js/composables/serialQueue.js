/**
 * Runs async tasks one after another, in tap order, so quick taps on one order never race each other.
 * If a task fails, the tasks queued behind it are dropped (they were based on a state that no longer holds)
 * and onError is called once.
 */
export function createSerialQueue({ onError } = {}) {
    let tail = Promise.resolve();
    let generation = 0;
    let pending = 0;
    const listeners = new Set();

    const notify = () => listeners.forEach((fn) => fn(pending));

    function push(task) {
        const myGeneration = generation;
        pending += 1;
        notify();

        const run = tail.then(async () => {
            if (myGeneration !== generation) return undefined;
            try {
                return await task();
            } catch (error) {
                generation += 1;
                onError?.(error);
                return undefined;
            }
        }).finally(() => {
            pending -= 1;
            notify();
        });
        tail = run;
        return run;
    }

    return {
        push,
        onChange: (fn) => listeners.add(fn),
        get pending() {
            return pending;
        },
    };
}
