<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Console\Simulate;
use KramKit\ShippingPaymentRestrictions\Model\Simulator;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SimulateCommandTest extends TestCase
{
    public function testOnlyScenariosWithinTheByteLimitReachTheSimulator(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'scenario-');
        self::assertNotFalse($file);
        try {
            $state = $this->createMock(State::class);
            $state->expects(self::once())->method('emulateAreaCode')
                ->willReturnCallback(static fn ($area, callable $run) => $run());
            $simulator = $this->createMock(Simulator::class);
            $simulator->expects(self::once())->method('compare')->with(['id' => 1], null)
                ->willReturn(['empty' => false, 'stranded' => false]);
            $tester = new CommandTester(new Simulate($simulator, $state));

            file_put_contents($file, str_pad('{"id":1}', 300000));
            self::assertSame(0, $tester->execute(['scenario' => $file]));
            file_put_contents($file, ' ', FILE_APPEND);
            self::assertSame(1, $tester->execute(['scenario' => $file]));
            self::assertStringContainsString('300 KB', $tester->getDisplay());
        } finally {
            unlink($file);
        }
    }
}
