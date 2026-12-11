<?php

declare(strict_types=1);

if (class_exists('WP_Error')) {
    return;
}

class WP_Error
{
    /** @var string|int */
    private $code;

    private string $message;

    /** @var mixed */
    private $data;

    /**
     * @param string|int $code
     * @param mixed $data
     */
    public function __construct($code = '', string $message = '', $data = '')
    {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    /**
     * @return string|int
     */
    public function get_error_code()
    {
        return $this->code;
    }

    public function get_error_message(): string
    {
        return $this->message;
    }

    /**
     * @return mixed
     */
    public function get_error_data()
    {
        return $this->data;
    }
}
