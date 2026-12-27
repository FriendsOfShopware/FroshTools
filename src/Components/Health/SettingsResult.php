<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health;

use Shopware\Core\Framework\Struct\Struct;

class SettingsResult extends Struct
{
    public const GREEN = 'STATE_OK';
    public const WARNING = 'STATE_WARNING';
    public const ERROR = 'STATE_ERROR';
    public const INFO = 'STATE_INFO';

    public string $current;

    public string $recommended;

    public string $state;

    public string $id;

    public string $acknowledgement = '';

    protected string $snippet;

    public static function ok(string $id, string $snippet, string $current = '', string $recommended = ''): self
    {
        $me = new self();
        $me->id = $id;
        $me->state = self::GREEN;
        $me->snippet = $snippet;
        $me->current = $current;
        $me->recommended = $recommended;

        return $me;
    }

    public static function warning(string $id, string $snippet, string $current = '', string $recommended = ''): self
    {
        $me = new self();
        $me->id = $id;
        $me->state = self::WARNING;
        $me->snippet = $snippet;
        $me->current = $current;
        $me->recommended = $recommended;

        return $me;
    }

    public static function error(string $id, string $snippet, string $current = '', string $recommended = ''): self
    {
        $me = new self();
        $me->id = $id;
        $me->state = self::ERROR;
        $me->snippet = $snippet;
        $me->current = $current;
        $me->recommended = $recommended;

        return $me;
    }

    public static function info(string $id, string $snippet, string $current = '', string $recommended = ''): self
    {
        $me = new self();
        $me->id = $id;
        $me->state = self::INFO;
        $me->snippet = $snippet;
        $me->current = $current;
        $me->recommended = $recommended;

        return $me;
    }

    /**
     * @return array<string, string>
     */
    public function toToolData(): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->snippet,
            'state' => $this->state,
            'current' => $this->current,
            'recommended' => $this->recommended,
        ];

        if ($this->acknowledgement !== '') {
            $data['acknowledgement'] = $this->acknowledgement;
        }

        return $data;
    }
}
