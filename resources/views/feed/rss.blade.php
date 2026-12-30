{!! '<?xml version="1.0" encoding="UTF-8"?>' !!}
{!! '<?xml-stylesheet type="text/xsl" href="'.e(asset('feed.xsl')).'"?>' !!}
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
    <channel>
        <title>{{ $siteTitle }}</title>
        <link>{{ $siteUrl }}</link>
        <description>{{ $siteDescription }}</description>
        <language>es-es</language>
        <lastBuildDate>{{ $lastBuildDate->toRfc2822String() }}</lastBuildDate>
        <atom:link href="{{ $selfUrl }}" rel="self" type="application/rss+xml" />
@foreach($items as $item)
        <item>
            <title>{{ $item['title'] }}</title>
            <link>{{ $item['link'] }}</link>
            <guid isPermaLink="true">{{ $item['guid'] }}</guid>
            <pubDate>{{ $item['pubDate']->toRfc2822String() }}</pubDate>
            <category>{{ $item['category'] }}</category>
            <description>{{ $item['description'] }}</description>
@if(!empty($item['imageUrl']))
            <enclosure url="{{ $item['imageUrl'] }}" length="0" type="image/webp" />
@endif
        </item>
@endforeach
    </channel>
</rss>
