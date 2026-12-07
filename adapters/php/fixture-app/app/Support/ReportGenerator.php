<?php

namespace FixtureApp\Support;

use FixtureApp\Models\Order;

interface ReportFormatter
{
    public function format(Order $order): string;
}

class ReportGenerator
{
    public function generate(Order $order): string
    {
        // Anonymous class: a formatter defined inline, with no named symbol.
        $formatter = new class implements ReportFormatter {
            public function format(Order $order): string
            {
                return 'order:' . $order->status;
            }
        };

        return $this->render($formatter, $order);
    }

    private function render(ReportFormatter $formatter, Order $order): string
    {
        return $formatter->format($order);
    }
}
