<?php

namespace Tests\Unit\Tallora;

use App\Tallora\Import\CsvFile;
use App\Tallora\Import\Layout;
use App\Tallora\Import\Review;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Banks' CSV exports, in the layouts each bank uses, read into Kippan's
 * convention: spending negative, income positive, in cents. The rows are
 * made up; the layouts are the banks'.
 */
class BankCsvLayoutTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{0: string, 1: int, 2: string}>}>
     */
    public static function files(): array
    {
        return [
            'Chase credit card: one column, purchases negative' => [
                "Transaction Date,Post Date,Description,Category,Type,Amount,Memo\n".
                "12/03/2026,12/04/2026,STARBUCKS STORE 12345,Food & Drink,Sale,-5.75,\n".
                "12/01/2026,12/01/2026,Payment Thank You-Mobile,,Payment,250.00,\n",
                'Chase credit card',
                [['2026-12-03', -575, 'STARBUCKS STORE 12345'], ['2026-12-01', 25000, 'Payment Thank You-Mobile']],
            ],
            'Chase checking' => [
                "Details,Posting Date,Description,Amount,Type,Balance,Check or Slip #\n".
                "DEBIT,12/02/2026,\"WHOLEFDS MKT 10234\",-82.10,DEBIT_CARD,917.90,,\n".
                "CREDIT,12/01/2026,\"ACME PAYROLL\",\"2,500.00\",ACH_CREDIT,1000.00,,\n",
                'Chase checking',
                [['2026-12-02', -8210, 'WHOLEFDS MKT 10234'], ['2026-12-01', 250000, 'ACME PAYROLL']],
            ],
            'American Express: purchases positive' => [
                "Date,Description,Card Member,Account #,Amount\n".
                "12/03/2026,DELTA AIR LINES,SAM SAMPLE,-11005,412.30\n".
                "12/01/2026,AUTOPAY PAYMENT - THANK YOU,SAM SAMPLE,-11005,-300.00\n",
                'American Express',
                [['2026-12-03', -41230, 'DELTA AIR LINES'], ['2026-12-01', 30000, 'AUTOPAY PAYMENT - THANK YOU']],
            ],
            'Capital One: money out and in in two columns' => [
                "Transaction Date,Posted Date,Card No.,Description,Category,Debit,Credit\n".
                "2026-12-03,2026-12-04,1234,SHELL OIL 5744,Gas/Automotive,41.07,\n".
                "2026-12-01,2026-12-01,1234,CAPITAL ONE MOBILE PYMT,Payment/Credit,,200.00\n",
                'Capital One',
                [['2026-12-03', -4107, 'SHELL OIL 5744'], ['2026-12-01', 20000, 'CAPITAL ONE MOBILE PYMT']],
            ],
            'Citi: payments as a negative credit' => [
                "Status,Date,Description,Debit,Credit\n".
                "Cleared,12/03/2026,\"TRADER JOE'S #552\",54.20,\n".
                "Cleared,12/01/2026,ONLINE PAYMENT THANK YOU,,-150.00\n",
                'Citi',
                [['2026-12-03', -5420, "TRADER JOE'S #552"], ['2026-12-01', 15000, 'ONLINE PAYMENT THANK YOU']],
            ],
            'Discover: purchases positive' => [
                "Trans. Date,Post Date,Description,Amount,Category\n".
                "12/03/2026,12/03/2026,NETFLIX.COM,15.49,Services\n".
                "12/01/2026,12/01/2026,INTERNET PAYMENT - THANK YOU,-100.00,Payments and Credits\n",
                'Discover',
                [['2026-12-03', -1549, 'NETFLIX.COM'], ['2026-12-01', 10000, 'INTERNET PAYMENT - THANK YOU']],
            ],
            'Bank of America checking: a summary above the header' => [
                "Description,,Summary Amt.\n".
                "Beginning balance as of 11/01/2026,,\"1,000.00\"\n".
                "Ending balance as of 12/03/2026,,\"3,417.90\"\n".
                "\n".
                "Date,Description,Amount,Running Bal.\n".
                "12/02/2026,\"WHOLEFDS MKT 10234\",\"-82.10\",\"917.90\"\n".
                "12/03/2026,\"ACME PAYROLL\",\"2,500.00\",\"3,417.90\"\n",
                'Bank of America checking',
                [['2026-12-02', -8210, 'WHOLEFDS MKT 10234'], ['2026-12-03', 250000, 'ACME PAYROLL']],
            ],
            'Wells Fargo: no header row' => [
                "\"12/03/2026\",\"-5.75\",\"*\",\"\",\"STARBUCKS STORE 12345\"\n".
                "\"12/01/2026\",\"2500.00\",\"*\",\"\",\"ACME PAYROLL DIRECT DEP\"\n".
                "\"11/30/2026\",\"-61.02\",\"*\",\"\",\"COSTCO WHSE #0123\"\n",
                '',
                [['2026-12-03', -575, 'STARBUCKS STORE 12345'], ['2026-12-01', 250000, 'ACME PAYROLL DIRECT DEP'], ['2026-11-30', -6102, 'COSTCO WHSE #0123']],
            ],
            'An unknown bank, day-first dates, purchases positive' => [
                "\u{FEFF}Booking Date,Merchant,Value\n".
                "31/12/2026,Corner Cafe,4.20\n".
                "30/12/2026,Bakery,3.10\n".
                "29/12/2026,Refund from shop,-10.00\n",
                '',
                [['2026-12-31', -420, 'Corner Cafe'], ['2026-12-30', -310, 'Bakery'], ['2026-12-29', 1000, 'Refund from shop']],
            ],
        ];
    }

    /**
     * @param  list<array{0: string, 1: int, 2: string}>  $expected  Date, cents in Kippan's sign, description.
     */
    #[DataProvider('files')]
    public function test_each_banks_file_reads_into_kippans_convention(string $text, string $bank, array $expected): void
    {
        $file = CsvFile::parse($text);
        $layout = Layout::detect($file);

        $this->assertSame($bank, $layout->name);

        $read = array_map(fn ($row) => $layout->read($row), $file->rows);
        $this->assertSame($expected, array_map(fn ($r) => is_string($r) ? $r : [$r['date'], $r['cents'], $r['description']], $read));
    }

    public function test_a_layout_survives_being_saved(): void
    {
        $layout = Layout::detect(CsvFile::parse("Status,Date,Description,Debit,Credit\nCleared,12/03/2026,X,1.00,\n"));

        $this->assertEquals($layout, Layout::fromArray($layout->toArray()));
    }

    public function test_the_same_bank_gives_the_same_signature_whatever_the_rows(): void
    {
        $a = CsvFile::parse("Transaction Date,Post Date,Description,Category,Type,Amount,Memo\n12/03/2026,12/04/2026,A,,Sale,-1.00,\n");
        $b = CsvFile::parse("Transaction Date,Post Date,Description,Category,Type,Amount,Memo\n01/05/2027,01/06/2027,B,,Sale,-2.00,\n");

        $this->assertSame($a->signature(), $b->signature());
        $this->assertSame('columns:5', CsvFile::parse("\"12/03/2026\",\"-5.75\",\"*\",\"\",\"X\"\n")->signature());
    }

    public function test_amounts_in_the_forms_banks_write_them(): void
    {
        foreach (['12.50' => 1250, '-12.50' => -1250, '$1,234.56' => 123456, '(12.50)' => -1250, '+5' => 500, '12.5' => 1250, '7.00-' => -700, '' => null, 'n/a' => null] as $text => $cents) {
            $this->assertSame($cents, Layout::parseAmount((string) $text), "“{$text}”");
        }
    }

    public function test_merchants_are_recognized_across_store_numbers_and_card_payments_are_spotted(): void
    {
        $this->assertSame(Review::merchantKey('STARBUCKS STORE 12345 SEATTLE'), Review::merchantKey('Starbucks Store #99'));
        $this->assertSame('amazon mktpl', Review::merchantKey('AMAZON MKTPL*AB12C'));

        foreach (['Payment Thank You-Mobile', 'AUTOPAY PAYMENT - THANK YOU', 'CAPITAL ONE MOBILE PYMT', 'ONLINE PAYMENT THANK YOU', 'CHASE CREDIT CRD AUTOPAY'] as $payment) {
            $this->assertTrue(Review::isCardPayment($payment), $payment);
        }

        foreach (['STARBUCKS STORE 12345', 'ACME PAYROLL', 'PAYPAL *SHOP'] as $purchase) {
            $this->assertFalse(Review::isCardPayment($purchase), $purchase);
        }
    }
}
