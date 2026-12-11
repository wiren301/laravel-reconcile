<?php

namespace IonDonos\Reconcile\Core;

/** @internal */
final readonly class TypeDefaults
{
    public function __construct(
        public bool $text = true,
        public bool $integer = true,
        public bool $decimal = true,
        public bool $boolean = true,
        public bool $enum = true,
        public bool $dateTime = true,
        public bool $json = true,
    ) {}

    /**
     * @param  array<string, bool>  $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            text: $config['text'] ?? true,
            integer: $config['integer'] ?? true,
            decimal: $config['decimal'] ?? true,
            boolean: $config['boolean'] ?? true,
            enum: $config['enum'] ?? true,
            dateTime: $config['datetime'] ?? true,
            json: $config['json'] ?? true,
        );
    }

    public function enabledFor(FieldType $type): bool
    {
        return match ($type) {
            FieldType::Text => $this->text,
            FieldType::Integer => $this->integer,
            FieldType::Decimal => $this->decimal,
            FieldType::Boolean => $this->boolean,
            FieldType::Enum => $this->enum,
            FieldType::DateTime => $this->dateTime,
            FieldType::Json => $this->json,
            default => false,
        };
    }
}
