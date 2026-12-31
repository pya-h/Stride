<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

use JsonException;
use ReflectionClass;

final readonly class JsonEventSerializer implements EventSerializer
{
    public function serialize(object $event): OutboxMessage
    {
        try {
            $payload = json_encode(get_object_vars($event), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $error) {
            throw new \InvalidArgumentException(
                'Event ' . $event::class . ' must contain JSON-serializable public properties.',
                previous: $error,
            );
        }

        $now = time();

        return new OutboxMessage(
            eventClass: $event::class,
            payload: $payload,
            headers: [],
            createdAt: $now,
            availableAt: $now,
        );
    }

    public function deserialize(OutboxMessage $message): object
    {
        if (!class_exists($message->eventClass)) {
            throw new \InvalidArgumentException('Outbox event class does not exist: ' . $message->eventClass);
        }

        try {
            $data = json_decode($message->payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new \InvalidArgumentException('Outbox event payload is invalid JSON.', previous: $error);
        }
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Outbox event payload must decode to an object.');
        }

        $reflection = new ReflectionClass($message->eventClass);
        if (!$reflection->isInstantiable()) {
            throw new \InvalidArgumentException('Outbox event class is not instantiable: ' . $message->eventClass);
        }

        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            $event = $reflection->newInstance();
            foreach ($data as $property => $value) {
                if (!is_string($property) || !$reflection->hasProperty($property)) {
                    throw new \InvalidArgumentException('Unknown outbox event property: ' . (string) $property);
                }
                $prop = $reflection->getProperty($property);
                if (!$prop->isPublic() || $prop->isStatic()) {
                    throw new \InvalidArgumentException('Outbox event property must be public and non-static: ' . $property);
                }
                $prop->setValue($event, $value);
            }

            return $event;
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            if (!array_key_exists($name, $data)) {
                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();

                    continue;
                }

                throw new \InvalidArgumentException('Missing outbox event property: ' . $name);
            }
            $arguments[] = $data[$name];
        }

        /** @var object */
        return $reflection->newInstanceArgs($arguments);
    }
}
