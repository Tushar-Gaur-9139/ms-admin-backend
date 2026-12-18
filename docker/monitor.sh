#!/bin/bash

while true; do
    echo "[RESOURCE MONITOR] $(date -u)"

    if [ -r /sys/fs/cgroup/memory.current ]; then
        echo "Memory usage:"
        cat /sys/fs/cgroup/memory.current

        echo "Memory limit:"
        cat /sys/fs/cgroup/memory.max

        echo "Memory events:"
        cat /sys/fs/cgroup/memory.events
    fi

    echo "----------------------------------------"

    sleep 60
done