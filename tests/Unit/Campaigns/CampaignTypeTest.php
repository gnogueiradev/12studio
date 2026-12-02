<?php

namespace Tests\Unit\Campaigns;

use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Models\OutboundEmail;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A tabela dos tipos de campanha: o tipo decide a familia, o tema, o `kind`
 * das linhas da caixa de saida, os segmentos e os blocos permitidos.
 */
class CampaignTypeTest extends TestCase
{
    private const ALL_BLOCKS = ['heading', 'text', 'image', 'button', 'products', 'coupon', 'divider', 'columns'];

    /**
     * @return array<string, array{string, string, ?string, string, list<string>, list<string>}>
     */
    public static function types(): array
    {
        $marketing = ['all', 'never_bought', 'category', 'inactive_90'];

        return [
            'newsletter' => ['newsletter', EmailFamily::MARKETING, 'monthly', 'newsletter', $marketing, self::ALL_BLOCKS],
            'launch' => ['launch', EmailFamily::MARKETING, 'news', 'campaign_launch', $marketing, self::ALL_BLOCKS],
            'promo' => ['promo', EmailFamily::MARKETING, 'promos', 'campaign_promo', $marketing, self::ALL_BLOCKS],
            'customers' => ['customers', EmailFamily::CUSTOMER, null, 'campaign_customers', ['all', 'category', 'inactive_90'], self::ALL_BLOCKS],
            'service' => ['service', EmailFamily::TRANSACTIONAL, null, 'campaign_service', ['open_orders'], ['heading', 'text', 'image', 'button', 'divider', 'columns']],
        ];
    }

    /**
     * @param  list<string>  $segments
     * @param  list<string>  $blocks
     */
    #[DataProvider('types')]
    public function test_each_type_has_its_family_topic_kind_segments_and_blocks(
        string $type,
        string $family,
        ?string $topic,
        string $kind,
        array $segments,
        array $blocks,
    ): void {
        $this->assertSame($family, CampaignType::family($type));
        $this->assertSame($topic, CampaignType::topic($type));
        $this->assertSame($kind, CampaignType::kind($type));
        $this->assertSame($segments, CampaignType::segments($type));
        $this->assertSame($blocks, CampaignType::blocks($type));
        $this->assertNotSame('', CampaignType::label($type));
        $this->assertNotSame($type, CampaignType::label($type));
    }

    public function test_the_constants_and_all_list_the_five_types(): void
    {
        $this->assertSame('newsletter', CampaignType::NEWSLETTER);
        $this->assertSame('launch', CampaignType::LAUNCH);
        $this->assertSame('promo', CampaignType::PROMO);
        $this->assertSame('customers', CampaignType::CUSTOMERS);
        $this->assertSame('service', CampaignType::SERVICE);
        $this->assertSame(['newsletter', 'launch', 'promo', 'customers', 'service'], CampaignType::ALL);
    }

    public function test_the_newsletter_kind_is_the_one_used_today(): void
    {
        $this->assertSame(OutboundEmail::KIND_NEWSLETTER, CampaignType::kind(CampaignType::NEWSLETTER));
    }

    public function test_labels_are_in_portuguese(): void
    {
        $this->assertSame('Newsletter', CampaignType::label('newsletter'));
        $this->assertSame('Lançamento', CampaignType::label('launch'));
        $this->assertSame('Promoção', CampaignType::label('promo'));
        $this->assertSame('Clientes', CampaignType::label('customers'));
        $this->assertSame('Aviso de serviço', CampaignType::label('service'));
    }

    public function test_an_unknown_type_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CampaignType::family('flash_sale');
    }
}
