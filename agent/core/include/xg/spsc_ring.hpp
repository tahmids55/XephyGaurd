#pragma once
// Lock-free single-producer / single-consumer ring buffer for wait-free handoff from low-level hooks.
#include <atomic>
#include <cstddef>

namespace xg {

template <typename T, size_t Capacity>
class SpscRing {
    static_assert((Capacity & (Capacity - 1)) == 0 && Capacity >= 2, "Capacity must be a power of two >= 2");

public:
    bool push(const T& item) {
        const size_t h = head_.load(std::memory_order_relaxed);
        const size_t next = (h + 1) & (Capacity - 1);
        if (next == tail_.load(std::memory_order_acquire)) return false;
        buf_[h] = item;
        head_.store(next, std::memory_order_release);
        return true;
    }

    bool pop(T& out) {
        const size_t t = tail_.load(std::memory_order_relaxed);
        if (t == head_.load(std::memory_order_acquire)) return false;
        out = buf_[t];
        tail_.store((t + 1) & (Capacity - 1), std::memory_order_release);
        return true;
    }

    void reset() {
        head_.store(0, std::memory_order_relaxed);
        tail_.store(0, std::memory_order_relaxed);
    }

private:
    std::atomic<size_t> head_{0};
    std::atomic<size_t> tail_{0};
    T buf_[Capacity]{};
};

}  // namespace xg
