<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; color: #222; font-size: 14px; line-height: 1.5;">
    <p>Hello {{ $customer->attention ?: $customer->name }},</p>
    <p>
        Attached {{ $count === 1 ? 'is the bill of lading' : 'are the bills of lading' }}
        for your dry ice {{ $count === 1 ? 'delivery' : 'deliveries' }} on {{ $date->format('l, F j, Y') }}.
    </p>
    <p>Thank you,<br>Iceberg Dry Ice</p>
</body>
</html>
