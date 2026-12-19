import { ref, computed, watch, onUnmounted, toValue, getCurrentInstance } from 'vue'

// Share one 1s interval across all active countdowns instead of spawning N timers.
const sharedNow = ref(Date.now())
let sharedTimer = null
let activeConsumers = 0

function acquireSharedTick() {
  activeConsumers++
  if (sharedTimer === null) {
    sharedNow.value = Date.now()
    sharedTimer = setInterval(() => {
      sharedNow.value = Date.now()
    }, 1000)
  }
}

function releaseSharedTick() {
  if (activeConsumers > 0) {
    activeConsumers--
  }
  if (activeConsumers === 0 && sharedTimer !== null) {
    clearInterval(sharedTimer)
    sharedTimer = null
  }
}

export function useCountdown(targetDate) {
  if (sharedTimer === null) {
    sharedNow.value = Date.now()
  }

  let subscribed = false

  function startTimer() {
    if (!subscribed) {
      subscribed = true
      acquireSharedTick()
    }
  }

  function stopTimer() {
    if (subscribed) {
      subscribed = false
      releaseSharedTick()
    }
  }

  const target = computed(() => {
    const val = toValue(targetDate)
    if (!val) return 0
    const parsed = new Date(val).getTime()
    return Number.isNaN(parsed) ? 0 : parsed
  })

  const diff = computed(() => Math.max(0, target.value - sharedNow.value))
  const isExpired = computed(() => diff.value <= 0)

  const days = computed(() => Math.floor(diff.value / 86400000))
  const hours = computed(() => Math.floor((diff.value % 86400000) / 3600000))
  const minutes = computed(() => Math.floor((diff.value % 3600000) / 60000))
  const seconds = computed(() => Math.floor((diff.value % 60000) / 1000))

  const label = computed(() => {
    if (isExpired.value) return 'Available now'
    if (days.value > 0) return `${days.value}d ${hours.value}h`
    if (hours.value > 0) return `${hours.value}h ${minutes.value}m`
    if (minutes.value > 0) return `${minutes.value}m ${seconds.value}s`
    return `${seconds.value}s`
  })

  watch(
    target,
    () => {
      if (sharedTimer === null) {
        sharedNow.value = Date.now()
      }
    },
    { flush: 'sync' },
  )

  watch(
    [target, isExpired],
    ([val, expired]) => {
      if (val > 0 && !expired) {
        startTimer()
      } else {
        stopTimer()
      }
    },
    { immediate: true },
  )

  if (getCurrentInstance()) {
    onUnmounted(stopTimer)
  }

  return {
    days,
    hours,
    minutes,
    seconds,
    isExpired,
    label,
  }
}
