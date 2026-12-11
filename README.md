# DatumBridge_Chatbot

Module Magento 2 nối cửa hàng với trợ lý AI (chatbox DatumBridge / Weaver) nhúng trên website.

Module **chỉ tạo yêu cầu, kiểm tra điều kiện và ghi log**. Hoàn tiền, hủy đơn thật và xuất kho đổi hàng vẫn do nhân viên làm trong Magento.

- Gói composer: `datumbridge/module-chatbot`
- Yêu cầu: PHP >= 8.1; Magento có các module Customer, Store, Sales, Catalog, CatalogInventory, ConfigurableProduct.

## Module làm gì

```
Khách trên website --> Chatbox (iframe) --> Trợ lý AI (Weaver / cms-backend)
        |                                          |
        | cookie phiên, vé khách hàng              | gọi tool (magento-mcp)
        v                                          v
  Magento storefront  <------ /weaver/* <------ magento-mcp
  (module DatumBridge_Chatbot)
        |
        v
  Admin Magento: AI Support Tickets, AI Size Exchanges, log đơn hàng
```

Mọi thao tác trên đơn do trợ lý AI gọi qua magento-mcp tới các endpoint `/weaver/*` của module. Chatbox chỉ gọi thẳng Magento trong hai trường hợp: lấy phiên đăng nhập và upload ảnh cho ticket.

## Chức năng cho khách

| Chức năng | Endpoint | Nội dung |
|---|---|---|
| Đồng bộ đăng nhập | `/weaver/session/pat` | Khi khách đăng nhập, module tạo phiên Weaver và các cookie (`weaver_customer_pat`, `weaver_conversation_id`, `weaver_customer_token`). Đăng xuất thì thu hồi. |
| Tra cứu đơn (khách vãng lai) | `/weaver/order/lookup` | Mã đơn + email hoặc SĐT. Trả trạng thái, timeline 4 bước, sản phẩm, mã vận đơn, các cờ khách còn làm được gì. |
| Tra cứu đơn (đã đăng nhập) | `/weaver/customer/orders`, `/weaver/customer/order` | Danh sách đơn (tối đa 10 đơn mỗi trang) và chi tiết một đơn, dùng vé khách hàng. |
| Đổi địa chỉ / ghi chú | `/weaver/order/updateDelivery` | Đơn `pending`, chưa thanh toán, chưa đóng gói. Tối đa 3 lần mỗi đơn mỗi 24 giờ. Ghi chú tối đa 500 ký tự. |
| Đổi size trước khi đóng gói | `/weaver/exchange/options`, `create`, `status` | Tạo yêu cầu `EX…`. Chỉ đổi size, không đổi màu hay sản phẩm khác. |
| Ticket hỗ trợ | `/weaver/ticket/options`, `create`, `status` | Tạo ticket `TK…`: khiếu nại, hoàn trả, đổi hàng sau nhận, hủy đơn. |
| Upload ảnh ticket | `/weaver/ticket/upload` | Tối đa 5 ảnh mỗi ticket, mỗi ảnh <= 5MB, chỉ JPG, PNG, WEBP (kiểm tra theo nội dung file). Ảnh lưu ở `var/datumbridge/tickets/<ticket id>/`, không có URL công khai. |

### Điều kiện đổi size

1. Đơn thuộc "Editable Statuses" (mặc định `pending`), chưa thanh toán, chưa đóng gói.
2. Sản phẩm nguyên giá (hàng giảm giá không được đổi, trừ khi bật "Allow Exchange for Discounted Items").
3. Mỗi sản phẩm chỉ đổi một lần.
4. Size mới còn hàng.

Trạng thái: Đã tạo yêu cầu, Đang kiểm tra, Đổi size thành công, hoặc Từ chối. Nhân viên đổi trạng thái trong Admin.

### Loại ticket

| Loại | Khi nào tạo được | Khách cung cấp |
|---|---|---|
| Khiếu nại | Luôn được | Mô tả; chọn sản phẩm nếu liên quan sản phẩm |
| Hoàn trả hàng | Đơn đã giao | Sản phẩm, số lượng, lý do (chọn từ danh sách mẫu), ảnh sản phẩm (bắt buộc) |
| Đổi hàng sau khi nhận | Đơn đã giao | Sản phẩm, số lượng, size muốn đổi |
| Yêu cầu hủy đơn | Đơn chưa vận chuyển; mỗi đơn một yêu cầu đang mở | Không bắt buộc. Đơn đã thanh toán thì ticket ghi chú "cần hoàn tiền" |

Mỗi ticket hoàn trả hoặc đổi hàng là một sản phẩm, gắn với mã đơn gốc. Trạng thái: Đã tiếp nhận, Đang xử lý, Chờ phản hồi khách, Đã giải quyết.

## Chức năng cho nhân viên (Admin)

| Màn hình | Vị trí | Tác dụng |
|---|---|---|
| AI Support Tickets | Sales > Operations | Danh sách ticket, lọc theo loại, lý do, trạng thái; xem ảnh; đổi trạng thái hàng loạt; trang chi tiết có sửa trạng thái, loại và ghi chú nội bộ (khách không thấy). |
| AI Size Exchanges | Sales > Operations | Danh sách yêu cầu đổi size, đổi trạng thái hàng loạt. |
| Log đơn hàng | Bảng `datumbridge_order_case_log` | Chỉ thêm dòng, không sửa hay xóa. Ghi loại việc, hành động, trạng thái trước và sau, người thao tác (khách qua AI hoặc tên admin), chi tiết JSON. Mỗi sự kiện còn thành comment trong lịch sử đơn. |

Phân quyền ở System > User Roles > Role Resources:

| Quyền | Cho phép |
|---|---|
| `DatumBridge_Chatbot::ticket` | Xem danh sách ticket |
| `DatumBridge_Chatbot::ticket_view` | Mở trang chi tiết ticket |
| `DatumBridge_Chatbot::ticket_update` | Sửa ticket, đổi trạng thái |
| `DatumBridge_Chatbot::exchange` | Xem yêu cầu đổi size |
| `DatumBridge_Chatbot::exchange_update` | Đổi trạng thái yêu cầu đổi size |
| `DatumBridge_Chatbot::config` | Sửa cấu hình module |

## Cài đặt

```bash
bin/magento module:enable DatumBridge_Chatbot   # lần đầu
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

`setup:upgrade` là bắt buộc: nó tạo bảng `datumbridge_order_case_log`, các cột mới của ticket và yêu cầu đổi size, và chạy patch `BackfillExchangeCaseLog` (điền case log cho các yêu cầu đổi size cũ).

## Cấu hình

Stores > Configuration > DatumBridge > Weaver Chatbot Integration.

### Customer Session PAT Settings

| Mục | Mặc định | Tác dụng |
|---|---|---|
| Enable Session PAT | Yes | Bật tắt đồng bộ phiên đăng nhập với chatbox |
| Weaver Gateway Base URL | `https://datumbridge-agent.yourdomain.com` (chỉ là chỗ điền sẵn, phải thay) | Địa chỉ nền tảng Weaver. **Nhập không kèm `/v1/de`**: module tự ghép `/v1/de/sessions`, `/v1/de/conversations`. |
| Weaver Surface API Key (`wek_...`) | trống | Khóa để module gọi Weaver, lưu mã hóa. Thiếu thì không tạo được hội thoại. |
| PAT Cookie TTL (Seconds) | 43200 | Thời hạn cookie mã phiên và vé khách hàng |
| Debug Logging | Yes | Log chi tiết để xử lý sự cố |

### AI Customer Service - Order Support

| Mục | Mặc định | Tác dụng |
|---|---|---|
| Enable Guest Order Lookup | Yes | Bật tắt toàn bộ endpoint hỗ trợ đơn hàng |
| Order Access Token TTL (Seconds) | 1800 | Thời hạn của mã quyền truy cập đơn và mã upload ảnh |
| Estimated Delivery: Days After Order / After Shipment | 5 / 3 | Tính ngày giao dự kiến |
| Packing Statuses | trống | Trạng thái coi là "đang đóng gói" (không còn đổi được) |
| Delivered Statuses | trống | Trạng thái coi là "đã giao" (điều kiện hoàn trả, đổi hàng) |
| Editable Statuses | `pending` | Trạng thái còn được đổi size hoặc đổi thông tin giao hàng |
| Allow Exchange for Discounted Items | No | Hàng giảm giá có được đổi size không |

Sau khi cài: điền Weaver Gateway Base URL và API Key, chọn Packing Statuses và Delivered Statuses theo quy trình của cửa hàng, cấp quyền cho role CSKH.

## Chèn chatbox lên website

Module **không tự chèn script chatbox**. Khách dán script vào Content > Design > Configuration > HTML Head > Scripts and Style Sheets:

```html
<script async type="text/javascript" id="chatbot-script"
        src="<CHATBOX_URL>/chatbox.platform.js"
        source="<CHATBOX_URL>"
        data-slug="<SLUG>"
        platform="WEB"></script>
```

Chatbox phải cho phép miền của website nhúng nó: thêm miền vào biến môi trường `HEADER_CSP_FRAME_ANCESTORS` của chatbox.

## Bảo mật và giới hạn

- Mọi thao tác trên đơn cần đơn đã xác minh (mã đơn + email/SĐT, hoặc vé khách hàng). Sau khi xác minh, khách nhận mã quyền truy cập đơn (`dbo1.`, mặc định 30 phút); thao tác dùng mã này, không dùng ID đơn.
- Các mã đều có chữ ký HMAC (crypt key của Magento) và hạn dùng: vé khách hàng `dbc1.`, mã quyền truy cập đơn `dbo1.`, mã upload ảnh `dbu1.`. Vé khách hàng bị thu hồi khi đăng xuất.
- Chống dò mã đơn: không tìm thấy đơn và sai email/SĐT trả cùng một lỗi; mỗi mã đơn và mỗi email/SĐT chỉ được sai 5 lần trong 30 phút; mỗi IP tối đa 600 request mỗi 10 phút.
- Giới hạn mỗi đơn trong 24 giờ: 3 lần đổi địa chỉ, 10 yêu cầu đổi size, 5 ticket.
- Tên và SĐT trả về chatbox được che một phần.

## Dữ liệu module tạo ra

| Bảng | Nội dung |
|---|---|
| `datumbridge_exchange_request` | Yêu cầu đổi size (EX…) |
| `datumbridge_support_ticket` | Ticket (TK…) |
| `datumbridge_support_ticket_image` | Thông tin ảnh ticket |
| `datumbridge_order_case_log` | Log đơn hàng |

Module còn ghi comment vào lịch sử đơn (`sales_order_status_history`) và cập nhật địa chỉ giao hàng của đơn khi khách đổi địa chỉ.

## Ngoài phạm vi module

- Thêm vào giỏ và tra cứu sản phẩm: chatbox tự làm bằng GraphQL và `/checkout/cart/add` của Magento.
- Nội dung trả lời và luồng hội thoại của AI: nằm ở Weaver, cms-backend và magento-mcp.
- Hoàn tiền, hủy đơn thật, xuất kho đổi hàng: nhân viên làm trong Magento.
