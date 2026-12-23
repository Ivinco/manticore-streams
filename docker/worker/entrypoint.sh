#!/bin/bash

# By default the heap is a share of the container memory limit: MAX_RAM_PERCENTAGE,
# 65 if it is not set. The rest is left for non-heap memory (metaspace, threads,
# buffers), so the kernel does not kill the container before the JVM reaches its own
# limit. MAX_RAM overrides this: the JVM then sizes the heap as if the machine had
# that much memory (a quarter of it).
if [ -z "$MAX_RAM" ]
then
HEAP_OPTION="-XX:MaxRAMPercentage=${MAX_RAM_PERCENTAGE:-65}"
else
HEAP_OPTION="-XX:MaxRAM=$(numfmt --from=iec "$MAX_RAM")"
fi

echo "Heap option: $HEAP_OPTION"
# An OutOfMemoryError in a scheduled task would stop that task silently: exit, so
# that the container is restarted.
java -jar "$HEAP_OPTION" -XX:+ExitOnOutOfMemoryError -XX:MaxHeapFreeRatio=50 -XX:+UnlockExperimentalVMOptions -XX:+UseG1GC KafkaHandler.jar
